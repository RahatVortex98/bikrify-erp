<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\CashBankAccount;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReturn;
use App\Models\RegisterSession;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingPostingService;
use App\Services\CashBankService;
use App\Services\CustomerService;
use App\Services\FinancialReportService;
use App\Services\InventoryService;
use App\Services\JournalService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\RegisterService;
use App\Services\SaleService;
use App\Services\SupplierService;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenant(string $plan = 'professional'): array
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $suffix = substr(uniqid(), -6);
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner-'.$suffix.'@acme.test',
            'password' => 'password123', 'business_name' => 'Acme Traders '.$suffix,
            'industry_slug' => 'general_retail', 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->firstOrFail();
        $warehouse = $tenant->warehouses()->firstOrFail();

        return [$tenant, $owner, $branch, $warehouse];
    }

    private function account(Tenant $tenant, string $code): Account
    {
        return Account::where('tenant_id', $tenant->id)->where('code', $code)->firstOrFail();
    }

    private function glBalance(Tenant $tenant, string $code): string
    {
        return app(JournalService::class)->accountBalance($this->account($tenant, $code));
    }

    /** Net movement (debit - credit) of posted lines on an account for one source. */
    private function sourceLines(Tenant $tenant, string $sourceType, int $sourceId): \Illuminate\Support\Collection
    {
        return JournalLine::where('tenant_id', $tenant->id)
            ->whereHas('entry', fn ($q) => $q->where('source_type', $sourceType)->where('source_id', $sourceId)->where('status', JournalEntry::POSTED))
            ->with('account')->get();
    }

    private function assertLine(\Illuminate\Support\Collection $lines, string $code, string $debit, string $credit, string $message = ''): void
    {
        $line = $lines->first(fn ($l) => $l->account->code === $code);
        $this->assertNotNull($line, $message ?: "No journal line for account {$code}.");
        $this->assertSame($debit, (string) $line->debit, $message ?: "Debit mismatch for {$code}.");
        $this->assertSame($credit, (string) $line->credit, $message ?: "Credit mismatch for {$code}.");
    }

    private function makeProduct(Tenant $tenant, User $owner, array $overrides = []): Product
    {
        return app(ProductService::class)->createProduct($tenant, $owner, array_merge([
            'name' => 'Widget', 'sku' => 'WDG-1', 'purchase_price' => 100, 'selling_price' => 150,
        ], $overrides));
    }

    private function stock(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, array $lines): void
    {
        app(InventoryService::class)->openingStock($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => $lines,
            'idempotency_key' => 'stock:'.uniqid(),
        ]);
    }

    private function available(Tenant $tenant, Branch $branch, Warehouse $warehouse, Product $product): float
    {
        $balance = \App\Models\StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->first();

        return $balance ? $balance->availableQuantity() : 0.0;
    }

    private function makeSupplier(Tenant $tenant, User $owner, array $overrides = []): Supplier
    {
        return app(SupplierService::class)->createSupplier($tenant, $owner, array_merge([
            'name' => 'Acme Supplies', 'phone' => '01700000000', 'opening_balance' => 0,
        ], $overrides));
    }

    private function orderedPurchase(Tenant $tenant, User $owner, Supplier $supplier, Branch $branch, Warehouse $warehouse, array $lines): Purchase
    {
        $svc = app(PurchaseService::class);
        $purchase = $svc->createPurchase($tenant, $owner, [
            'supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'order_date' => now()->toDateString(), 'lines' => $lines,
        ]);

        return $svc->orderPurchase($purchase, $owner);
    }

    private function receive(Tenant $tenant, User $owner, Purchase $purchase, array $lines, ?string $key = null): \App\Models\PurchaseReceipt
    {
        return app(PurchaseService::class)->receivePurchase($purchase, $owner, [
            'branch_id' => $purchase->branch_id, 'warehouse_id' => $purchase->warehouse_id,
            'receipt_date' => now()->toDateString(), 'lines' => $lines,
            'idempotency_key' => $key,
        ]);
    }

    private function checkout(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, array $lines, array $payments = [], array $extra = []): Sale
    {
        return app(SaleService::class)->checkout($tenant, $owner, array_merge([
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => $lines, 'payments' => $payments,
        ], $extra));
    }

    private function makeCustomer(Tenant $tenant, User $owner, array $overrides = []): Customer
    {
        return app(CustomerService::class)->createCustomer($tenant, $owner, array_merge([
            'name' => 'Rahim', 'phone' => '01800000000', 'opening_balance' => 0,
        ], $overrides));
    }

    // ------------------------------------------------------------------
    // Purchases
    // ------------------------------------------------------------------

    public function test_purchase_receipt_posts_inventory_and_payable(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        $receipt = $this->receive($tenant, $owner, $purchase, [
            ['purchase_item_id' => $purchase->items->first()->id, 'quantity' => 10],
        ]);

        $lines = $this->sourceLines($tenant, PurchaseReceipt::class, $receipt->id);
        $this->assertCount(2, $lines);
        $this->assertLine($lines, '1040', '1000.00', '0.00');
        $this->assertLine($lines, '2010', '0.00', '1000.00');
        $this->assertSame('1000.00', $this->glBalance($tenant, '2010'));

        $aging = app(FinancialReportService::class)->apAging($tenant, $owner, []);
        $this->assertSame('0.00', $aging['difference']);
        $this->assertSame('1000.00', $aging['totals']['total']);
    }

    public function test_partial_receipt_posts_partial_value(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        $receipt = $this->receive($tenant, $owner, $purchase, [
            ['purchase_item_id' => $purchase->items->first()->id, 'quantity' => 4],
        ]);

        $lines = $this->sourceLines($tenant, PurchaseReceipt::class, $receipt->id);
        $this->assertLine($lines, '1040', '400.00', '0.00');
        $this->assertLine($lines, '2010', '0.00', '400.00');
    }

    public function test_supplier_payment_posts_ap_and_cash(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        $this->receive($tenant, $owner, $purchase, [
            ['purchase_item_id' => $purchase->items->first()->id, 'quantity' => 10],
        ]);

        $payment = app(PurchaseService::class)->recordPayment($purchase->fresh(), $owner, [
            'amount' => 400, 'payment_method' => 'cash', 'payment_date' => now()->toDateString(),
            'idempotency_key' => 'pp:1',
        ]);
        $lines = $this->sourceLines($tenant, PurchasePayment::class, $payment->id);
        $this->assertLine($lines, '2010', '400.00', '0.00');
        $this->assertLine($lines, '1010', '0.00', '400.00');
        $this->assertSame('600.00', $this->glBalance($tenant, '2010'));
        $this->assertSame(600.0, app(SupplierService::class)->balanceDue($tenant, $supplier->fresh()));
    }

    public function test_purchase_return_posts_ap_and_inventory(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        $this->receive($tenant, $owner, $purchase, [
            ['purchase_item_id' => $purchase->items->first()->id, 'quantity' => 10],
        ]);

        $return = app(PurchaseService::class)->returnPurchase($purchase->fresh(), $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'return_date' => now()->toDateString(),
            'lines' => [['purchase_item_id' => $purchase->items->first()->id, 'quantity' => 3]],
            'idempotency_key' => 'pr:1',
        ]);
        $lines = $this->sourceLines($tenant, PurchaseReturn::class, $return->id);
        $this->assertLine($lines, '2010', '300.00', '0.00');
        $this->assertLine($lines, '1040', '0.00', '300.00');
        $this->assertSame('700.00', $this->glBalance($tenant, '2010'));
    }

    public function test_duplicate_receipt_posting_prevented(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        $payload = [['purchase_item_id' => $purchase->items->first()->id, 'quantity' => 10]];

        $first = $this->receive($tenant, $owner, $purchase, $payload, 'recv:dup:1');
        $second = $this->receive($tenant, $owner, $purchase->fresh(), $payload, 'recv:dup:1');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::PURCHASE)->count());
        $this->assertSame('1000.00', $this->glBalance($tenant, '2010'));
    }

    // ------------------------------------------------------------------
    // Sales
    // ------------------------------------------------------------------

    public function test_cash_sale_posts_revenue_vat_and_cogs(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 330]]);

        $lines = $this->sourceLines($tenant, Sale::class, $sale->id);
        $this->assertLine($lines, '1010', '330.00', '0.00');
        $this->assertLine($lines, '4010', '0.00', '300.00');
        $this->assertLine($lines, '2050', '0.00', '30.00');
        $this->assertLine($lines, '5010', '200.00', '0.00');
        $this->assertLine($lines, '1040', '0.00', '200.00');

        $tb = app(FinancialReportService::class)->trialBalance($tenant, $owner, []);
        $this->assertTrue($tb['balanced']);
    }

    public function test_credit_sale_posts_receivable(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $customer = $this->makeCustomer($tenant, $owner, ['credit_limit' => 10000]);
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [], ['customer_id' => $customer->id]);

        $lines = $this->sourceLines($tenant, Sale::class, $sale->id);
        $this->assertLine($lines, '1030', '330.00', '0.00');
        $this->assertLine($lines, '4010', '0.00', '300.00');

        $aging = app(FinancialReportService::class)->arAging($tenant, $owner, []);
        $this->assertSame('0.00', $aging['difference']);
        $this->assertSame('330.00', $aging['totals']['total']);
    }

    public function test_split_payment_posts_cash_bank_and_receivable(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $customer = $this->makeCustomer($tenant, $owner, ['credit_limit' => 10000]);
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [
            ['payment_method' => 'cash', 'amount' => 130],
            ['payment_method' => 'card', 'amount' => 100],
        ], ['customer_id' => $customer->id]);

        $lines = $this->sourceLines($tenant, Sale::class, $sale->id);
        $this->assertLine($lines, '1010', '130.00', '0.00');
        $this->assertLine($lines, '1020', '100.00', '0.00');
        $this->assertLine($lines, '1030', '100.00', '0.00');
        $this->assertLine($lines, '4010', '0.00', '300.00');
        $this->assertLine($lines, '2050', '0.00', '30.00');
    }

    public function test_cogs_uses_historical_cost_snapshot(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 300]]);

        // Change today's cost; the already-posted COGS must not move.
        $product->update(['purchase_price' => 999]);
        $lines = $this->sourceLines($tenant, Sale::class, $sale->id);
        $this->assertLine($lines, '5010', '200.00', '0.00');
    }

    public function test_customer_payment_posts_cash_and_receivable(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $customer = $this->makeCustomer($tenant, $owner, ['credit_limit' => 10000]);
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [], ['customer_id' => $customer->id]);

        $payment = app(SaleService::class)->recordPayment($sale->fresh(), $owner, [
            'payment_method' => 'cash', 'amount' => 330, 'idempotency_key' => 'custpay:1',
        ]);
        $lines = $this->sourceLines($tenant, SalePayment::class, $payment->id);
        $this->assertLine($lines, '1010', '330.00', '0.00');
        $this->assertLine($lines, '1030', '0.00', '330.00');
        $this->assertSame('0.00', $this->glBalance($tenant, '1030'));
        $this->assertSame('0.00', app(FinancialReportService::class)->arAging($tenant, $owner, [])['difference']);
    }

    public function test_sale_return_with_restock_posts_return_and_inventory(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 330]]);

        $return = app(SaleService::class)->returnSale($sale->fresh(), $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true]],
            'refund_method' => 'cash', 'idempotency_key' => 'sret:1',
        ]);

        $lines = $this->sourceLines($tenant, SaleReturn::class, $return->id);
        // Tax-inclusive return 165 = net 150 reversing revenue + 15 reversing VAT Payable.
        $this->assertLine($lines, '4020', '150.00', '0.00');
        $this->assertLine($lines, '2050', '15.00', '0.00');
        $this->assertLine($lines, '1010', '0.00', '165.00');
        $this->assertLine($lines, '1040', '100.00', '0.00');
        $this->assertLine($lines, '5010', '0.00', '100.00');
        $this->assertSame(9.0, $this->available($tenant, $branch, $warehouse, $product));

        $pl = app(FinancialReportService::class)->profitAndLoss($tenant, $owner, []);
        // Net revenue excludes VAT: 300 gross − 150 net sales return.
        $this->assertSame('150.00', $pl['net_revenue']);
        $this->assertSame('100.00', $pl['cogs']);
    }

    public function test_damaged_return_does_not_increase_inventory(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 300]]);

        app(SaleService::class)->returnSale($sale->fresh(), $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => false]],
            'refund_method' => 'cash', 'idempotency_key' => 'sret:dmg:1',
        ]);

        $this->assertSame(8.0, $this->available($tenant, $branch, $warehouse, $product));
        $this->assertSame('200.00', $this->glBalance($tenant, '5010'));
    }

    public function test_sale_cancellation_reverses_revenue_and_cogs(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 300]]);

        app(SaleService::class)->cancelSale($sale->fresh(), $owner, 'Customer changed mind');
        $this->assertSame(10.0, $this->available($tenant, $branch, $warehouse, $product));

        $pl = app(FinancialReportService::class)->profitAndLoss($tenant, $owner, []);
        $this->assertSame('0.00', $pl['net_revenue']);
        $this->assertSame('0.00', $pl['cogs']);
        // Paid cash is held as a customer advance (no auto-refund), not revenue.
        $this->assertSame('300.00', $this->glBalance($tenant, '2020'));
    }

    public function test_duplicate_sale_posting_prevented(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $data = [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 2]],
            'payments' => [['payment_method' => 'cash', 'amount' => 300]],
            'idempotency_key' => 'sale:dup:1',
        ];

        $first = app(SaleService::class)->checkout($tenant, $owner, $data);
        $second = app(SaleService::class)->checkout($tenant, $owner, $data);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Sale::where('tenant_id', $tenant->id)->count());
        $this->assertSame(2, JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::SALE)->count()); // main + COGS
    }

    public function test_sme_tenant_sale_posts_no_journals(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('sme');
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 300]]);

        $this->assertSame(Sale::COMPLETED, $sale->status);
        $this->assertSame(0, JournalEntry::where('tenant_id', $tenant->id)->count());
    }

    // ------------------------------------------------------------------
    // Advances, opening balances, registers
    // ------------------------------------------------------------------

    public function test_customer_advance_applied_to_sale_and_reconciles(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $customer = $this->makeCustomer($tenant, $owner, ['credit_limit' => 10000]);
        $cash = CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'cash')->firstOrFail();
        app(CashBankService::class)->recordCustomerAdvance($tenant, $owner, [
            'cash_bank_account_id' => $cash->id, 'customer_id' => $customer->id,
            'amount' => '500.00', 'transaction_date' => now()->toDateString(), 'idempotency_key' => 'cadv:1',
        ]);
        $this->assertSame('500.00', $this->glBalance($tenant, '2020'));

        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'advance', 'amount' => 300]], ['customer_id' => $customer->id]);

        $lines = $this->sourceLines($tenant, Sale::class, $sale->id);
        $this->assertLine($lines, '2020', '300.00', '0.00');
        $this->assertSame('200.00', $this->glBalance($tenant, '2020'));

        $statement = app(FinancialReportService::class)->customerStatement($tenant, $owner, $customer);
        $this->assertSame(200.0, $statement['advances']);
    }

    public function test_supplier_advance_applied_to_purchase_payment(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $cash = CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'cash')->firstOrFail();
        app(CashBankService::class)->recordSupplierAdvance($tenant, $owner, [
            'cash_bank_account_id' => $cash->id, 'supplier_id' => $supplier->id,
            'amount' => '800.00', 'transaction_date' => now()->toDateString(), 'idempotency_key' => 'sadv:1',
        ]);
        $this->assertSame('-800.00', $this->glBalance($tenant, '2030')); // debit balance on a credit-normal account

        $product = $this->makeProduct($tenant, $owner);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        $this->receive($tenant, $owner, $purchase, [
            ['purchase_item_id' => $purchase->items->first()->id, 'quantity' => 10],
        ]);

        $payment = app(PurchaseService::class)->recordPayment($purchase->fresh(), $owner, [
            'amount' => 800, 'payment_method' => 'advance', 'payment_date' => now()->toDateString(),
            'idempotency_key' => 'pp:adv:1',
        ]);
        $lines = $this->sourceLines($tenant, PurchasePayment::class, $payment->id);
        $this->assertLine($lines, '2010', '800.00', '0.00');
        $this->assertLine($lines, '2030', '0.00', '800.00');
        $this->assertSame('0.00', $this->glBalance($tenant, '2030'));
    }

    public function test_opening_balances_reconcile_with_general_ledger(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $customer = $this->makeCustomer($tenant, $owner, ['opening_balance' => 250]);
        $supplier = $this->makeSupplier($tenant, $owner, ['opening_balance' => 400]);

        $this->assertSame('250.00', $this->glBalance($tenant, '1030'));
        $this->assertSame('400.00', $this->glBalance($tenant, '2010'));
        $this->assertSame('0.00', app(FinancialReportService::class)->arAging($tenant, $owner, [])['difference']);
        $this->assertSame('0.00', app(FinancialReportService::class)->apAging($tenant, $owner, [])['difference']);

        $customer->refresh();
        $this->assertSame(250.0, app(CustomerService::class)->duesBalance($tenant, $customer));
    }

    public function test_register_shortage_posts_difference_only(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $svc = app(RegisterService::class);
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $session = $svc->openSession($tenant, $owner, [
            'branch_id' => $branch->id, 'opening_cash' => 0, 'idempotency_key' => 'reg:1',
        ]);
        $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 150]], ['register_session_id' => $session->id]);

        $closed = $svc->closeSession($session->fresh(), $owner, ['counted_cash' => 100]);
        $this->assertSame(-50.0, (float) $closed->difference);

        // Exactly one register journal (the shortage); sales journals are separate.
        $registerJournals = JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::REGISTER)->get();
        $this->assertCount(1, $registerJournals);
        $lines = $this->sourceLines($tenant, RegisterSession::class, $session->id);
        $this->assertLine($lines, '5090', '50.00', '0.00');
        $this->assertLine($lines, '1010', '0.00', '50.00');
    }

    public function test_reports_require_accounting_feature(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('sme');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(FinancialReportService::class)->trialBalance($tenant, $owner, []);
    }
}
