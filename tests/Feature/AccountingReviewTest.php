<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CashBankAccount;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingService;
use App\Services\CashBankService;
use App\Services\FinancialReportService;
use App\Services\InventoryService;
use App\Services\JournalService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\SupplierService;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AccountingReviewTest extends TestCase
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

    private function sourceLines(Tenant $tenant, string $sourceType, int $sourceId): \Illuminate\Support\Collection
    {
        return JournalLine::where('tenant_id', $tenant->id)
            ->whereHas('entry', fn ($q) => $q->where('source_type', $sourceType)->where('source_id', $sourceId)->where('status', JournalEntry::POSTED))
            ->with('account')->get();
    }

    private function assertLine(\Illuminate\Support\Collection $lines, string $code, string $debit, string $credit): void
    {
        $line = $lines->first(fn ($l) => $l->account->code === $code);
        $this->assertNotNull($line, "No journal line for account {$code}.");
        $this->assertSame($debit, (string) $line->debit, "Debit mismatch for {$code}.");
        $this->assertSame($credit, (string) $line->credit, "Credit mismatch for {$code}.");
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

    private function checkout(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, array $lines, array $payments = [], array $extra = []): Sale
    {
        return app(SaleService::class)->checkout($tenant, $owner, array_merge([
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => $lines, 'payments' => $payments,
        ], $extra));
    }

    private function returnSale(Sale $sale, User $owner, Branch $branch, Warehouse $warehouse, array $lines, string $refundMethod = 'cash', string $key = null): SaleReturn
    {
        return app(SaleService::class)->returnSale($sale->fresh(), $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => $lines, 'refund_method' => $refundMethod,
            'idempotency_key' => $key ?? 'sret:'.uniqid(),
        ]);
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

    private function postJournalAt(Tenant $tenant, User $owner, string $date, array $lines, string $key): JournalEntry
    {
        return app(JournalService::class)->postOnce($tenant, $owner, [
            'entry_date' => $date, 'description' => 'Review fixture', 'lines' => $lines,
        ], $key);
    }

    // ------------------------------------------------------------------
    // 1. Sales returns and VAT
    // ------------------------------------------------------------------

    public function test_partial_return_reverses_vat_and_restock_cogs(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 330]]);

        $return = $this->returnSale($sale, $owner, $branch, $warehouse, [
            ['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true],
        ]);

        $lines = $this->sourceLines($tenant, SaleReturn::class, $return->id);
        $this->assertLine($lines, '4020', '150.00', '0.00');
        $this->assertLine($lines, '2050', '15.00', '0.00');
        $this->assertLine($lines, '1010', '0.00', '165.00');
        $this->assertLine($lines, '1040', '100.00', '0.00');
        $this->assertLine($lines, '5010', '0.00', '100.00');
        $this->assertSame('15.00', $this->glBalance($tenant, '2050'));
        $this->assertSame('150.00', $this->glBalance($tenant, '4020'));
    }

    public function test_full_return_reverses_all_vat_and_cogs(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 330]]);

        $this->returnSale($sale, $owner, $branch, $warehouse, [
            ['sale_item_id' => $sale->items->first()->id, 'quantity' => 2, 'restock' => true],
        ]);

        $this->assertSame('0.00', $this->glBalance($tenant, '2050'));
        $this->assertSame('0.00', $this->glBalance($tenant, '5010'));
        $pl = app(FinancialReportService::class)->profitAndLoss($tenant, $owner, []);
        $this->assertSame('0.00', $pl['net_revenue']);
    }

    public function test_return_with_multiple_tax_rates(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $a = $this->makeProduct($tenant, $owner, ['name' => 'A', 'sku' => 'A-1', 'selling_price' => 100, 'tax_percent' => 10]);
        $b = $this->makeProduct($tenant, $owner, ['name' => 'B', 'sku' => 'B-1', 'selling_price' => 200, 'tax_percent' => 15]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $a->id, 'quantity' => 5, 'unit_cost' => 50],
            ['product_id' => $b->id, 'quantity' => 5, 'unit_cost' => 80],
        ]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $a->id, 'quantity' => 1],
            ['product_id' => $b->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 340]]);
        $this->assertSame('340.00', (string) $sale->grand_total);

        $return = $this->returnSale($sale, $owner, $branch, $warehouse, [
            ['sale_item_id' => $sale->items->firstWhere('product_id', $a->id)->id, 'quantity' => 1, 'restock' => true],
            ['sale_item_id' => $sale->items->firstWhere('product_id', $b->id)->id, 'quantity' => 1, 'restock' => true],
        ]);

        $lines = $this->sourceLines($tenant, SaleReturn::class, $return->id);
        $this->assertLine($lines, '4020', '300.00', '0.00');
        $this->assertLine($lines, '2050', '40.00', '0.00');
        $this->assertLine($lines, '1010', '0.00', '340.00');
    }

    public function test_return_tax_rounding(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['selling_price' => 99, 'tax_percent' => 15]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 60]]);
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 113.85]]);
        $this->assertSame('113.85', (string) $sale->grand_total);

        $return = $this->returnSale($sale, $owner, $branch, $warehouse, [
            ['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true],
        ]);

        $lines = $this->sourceLines($tenant, SaleReturn::class, $return->id);
        $this->assertLine($lines, '4020', '99.00', '0.00');
        $this->assertLine($lines, '2050', '14.85', '0.00');
        $this->assertLine($lines, '1010', '0.00', '113.85');
    }

    public function test_return_store_credit_and_credit_sale_reverse_vat(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $customer = app(\App\Services\CustomerService::class)->createCustomer($tenant, $owner, [
            'name' => 'Rahim', 'phone' => '01800000000', 'opening_balance' => 0, 'credit_limit' => 10000,
        ]);
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        // Store credit: paid sale returned to advances.
        $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 330]], ['customer_id' => $customer->id]);
        $return = $this->returnSale($sale, $owner, $branch, $warehouse, [
            ['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true],
        ], 'store_credit');
        $lines = $this->sourceLines($tenant, SaleReturn::class, $return->id);
        $this->assertLine($lines, '4020', '150.00', '0.00');
        $this->assertLine($lines, '2050', '15.00', '0.00');
        $this->assertLine($lines, '2020', '0.00', '165.00');

        // Credit sale: return reduces the receivable.
        $sale2 = $this->checkout($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [], ['customer_id' => $customer->id]);
        $return2 = $this->returnSale($sale2, $owner, $branch, $warehouse, [
            ['sale_item_id' => $sale2->items->first()->id, 'quantity' => 1, 'restock' => true],
        ], 'none');
        $lines2 = $this->sourceLines($tenant, SaleReturn::class, $return2->id);
        $this->assertLine($lines2, '4020', '150.00', '0.00');
        $this->assertLine($lines2, '2050', '15.00', '0.00');
        $this->assertLine($lines2, '1030', '0.00', '165.00');
        $this->assertSame('165.00', $this->glBalance($tenant, '1030'));
    }

    public function test_return_across_accounting_periods(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        try {
            Carbon::setTestNow('2026-12-09 10:00:00');
            $sale = $this->checkout($tenant, $owner, $branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 2],
            ], [['payment_method' => 'cash', 'amount' => 330]]);

            Carbon::setTestNow('2027-01-15 10:00:00');
            $return = $this->returnSale($sale, $owner, $branch, $warehouse, [
                ['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true],
            ]);

            $entry = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', SaleReturn::class)->where('source_id', $return->id)->where('type', JournalEntry::RETURN)->orderBy('id')->firstOrFail();
            $this->assertSame('2027-01-15', $entry->entry_date->toDateString());

            $reports = app(FinancialReportService::class);
            // December books still show the original VAT; January books show the reversal.
            $this->assertSame('30.00', $this->glBalanceAt($tenant, '2050', '2026-12-31'));
            $this->assertSame('15.00', $this->glBalanceAt($tenant, '2050', '2027-01-31'));
        } finally {
            Carbon::setTestNow();
        }
    }

    private function glBalanceAt(Tenant $tenant, string $code, string $asOf): string
    {
        return app(JournalService::class)->accountBalance($this->account($tenant, $code), $asOf);
    }

    // ------------------------------------------------------------------
    // 2. Supplier reconciliation
    // ------------------------------------------------------------------

    public function test_supplier_reconciliation_explains_unreceived_goods(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        app(PurchaseService::class)->receivePurchase($purchase, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'receipt_date' => now()->toDateString(),
            'lines' => [['purchase_item_id' => $purchase->items->first()->id, 'quantity' => 4]],
            'idempotency_key' => 'recv:rec:1',
        ]);
        app(PurchaseService::class)->recordPayment($purchase->fresh(), $owner, [
            'amount' => 100, 'payment_method' => 'cash', 'payment_date' => now()->toDateString(),
            'idempotency_key' => 'pp:rec:1',
        ]);

        $rec = app(FinancialReportService::class)->supplierReconciliation($tenant, $owner, $supplier);
        $this->assertSame('1000.00', $rec['po_total']);
        $this->assertSame('400.00', $rec['received_value']);
        $this->assertSame('600.00', $rec['unreceived_value']);
        $this->assertSame('300.00', $rec['recognized_payable']);
        $this->assertSame('300.00', $rec['gl_ap_balance']);
        $this->assertSame('0.00', $rec['difference']);
        $this->assertSame('900.00', $rec['operational_balance']);
        $this->assertSame('600.00', $rec['operational_explained_difference']);

        // A supplier advance is separate from AP and does not move the difference.
        $cash = CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'cash')->firstOrFail();
        app(CashBankService::class)->recordSupplierAdvance($tenant, $owner, [
            'cash_bank_account_id' => $cash->id, 'supplier_id' => $supplier->id,
            'amount' => '200.00', 'transaction_date' => now()->toDateString(), 'idempotency_key' => 'sadv:rec:1',
        ]);
        $rec2 = app(FinancialReportService::class)->supplierReconciliation($tenant, $owner, $supplier);
        $this->assertSame('200.00', $rec2['advances']);
        $this->assertSame('0.00', $rec2['difference']);
    }

    public function test_cancelled_purchase_order_is_not_a_payable(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
        ]);
        app(PurchaseService::class)->cancelPurchase($purchase, $owner);

        $rec = app(FinancialReportService::class)->supplierReconciliation($tenant, $owner, $supplier);
        $this->assertSame('0.00', $rec['po_total']);
        $this->assertSame('500.00', $rec['cancelled_po_total']);
        $this->assertSame('0.00', $rec['recognized_payable']);
        $this->assertSame('0.00', $rec['gl_ap_balance']);
        $this->assertSame('0.00', $rec['difference']);
    }

    // ------------------------------------------------------------------
    // 3. Retained earnings and fiscal-year closing (two years)
    // ------------------------------------------------------------------

    public function test_two_year_closing_carries_profit_then_loss_to_retained_earnings(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $svc = app(AccountingService::class);
        $fy1 = $svc->createFiscalYear($tenant, $owner, ['name' => 'FY 2025-26', 'start_date' => '2025-07-01', 'end_date' => '2026-06-30']);
        // The default fiscal year covering today (2026-07-01) is created
        // automatically at registration; reuse it instead of creating a
        // duplicate (MySQL DATE comparison correctly rejects duplicates
        // that SQLite's text storage masked).
        $fy2 = \App\Models\FiscalYear::where('tenant_id', $tenant->id)->whereDate('start_date', '2026-07-01')->first()
            ?? $svc->createFiscalYear($tenant, $owner, ['name' => 'FY 2026-27', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30']);
        $cash = $this->account($tenant, '1010');
        $revenue = $this->account($tenant, '4010');
        $rent = $this->account($tenant, '5020');

        // FY1 profit 800.
        $this->postJournalAt($tenant, $owner, '2025-08-10', [
            ['account_id' => $cash->id, 'debit' => 1000, 'credit' => 0],
            ['account_id' => $revenue->id, 'debit' => 0, 'credit' => 1000],
        ], 'fy1:rev:1');
        $this->postJournalAt($tenant, $owner, '2025-09-10', [
            ['account_id' => $rent->id, 'debit' => 200, 'credit' => 0],
            ['account_id' => $cash->id, 'debit' => 0, 'credit' => 200],
        ], 'fy1:exp:1');
        // FY2 loss 200.
        $this->postJournalAt($tenant, $owner, '2026-08-10', [
            ['account_id' => $cash->id, 'debit' => 500, 'credit' => 0],
            ['account_id' => $revenue->id, 'debit' => 0, 'credit' => 500],
        ], 'fy2:rev:1');
        $this->postJournalAt($tenant, $owner, '2026-09-10', [
            ['account_id' => $rent->id, 'debit' => 700, 'credit' => 0],
            ['account_id' => $cash->id, 'debit' => 0, 'credit' => 700],
        ], 'fy2:exp:1');

        $reports = app(FinancialReportService::class);
        $bs1 = $reports->balanceSheet($tenant, $owner, ['to' => '2026-06-30']);
        $this->assertTrue($bs1['balanced']);
        $this->assertSame('800.00', $bs1['assets']);
        $this->assertSame('800.00', $bs1['current_profit']);

        // Close FY1: profit moves to Retained Earnings.
        $svc->closeFiscalYear($fy1, $owner);
        $this->assertSame(FiscalYear::CLOSED, $fy1->fresh()->status);
        $this->assertSame('800.00', $this->glBalance($tenant, '3020'));
        $closing = JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::CLOSING)->firstOrFail();
        $this->assertSame('2026-06-30', $closing->entry_date->toDateString());

        // FY1 balance sheet still balances after closing (profit now in RE).
        $bs1After = $reports->balanceSheet($tenant, $owner, ['to' => '2026-06-30']);
        $this->assertTrue($bs1After['balanced']);
        $this->assertSame('0.00', $bs1After['current_profit']);
        $this->assertSame('800.00', $bs1After['equity_total']);

        // FY2 balance sheet carries accumulated retained earnings + FY2 loss.
        $bs2 = $reports->balanceSheet($tenant, $owner, ['to' => '2026-12-09']);
        $this->assertTrue($bs2['balanced']);
        $this->assertSame('600.00', $bs2['assets']);
        $this->assertSame('-200.00', $bs2['current_profit']);
        $this->assertSame('600.00', $bs2['equity_total']);

        // Duplicate closing is prevented.
        try {
            $svc->closeFiscalYear($fy1->fresh(), $owner);
            $this->fail('Duplicate fiscal-year closing was allowed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fiscal_year', $e->errors());
        }

        // Close FY2: accumulated retained earnings become 600.
        $svc->closeFiscalYear($fy2, $owner);
        $this->assertSame('600.00', $this->glBalance($tenant, '3020'));
        $bs2After = $reports->balanceSheet($tenant, $owner, ['to' => '2027-06-30']);
        $this->assertTrue($bs2After['balanced']);
        $this->assertSame('600.00', $bs2After['equity_total']);

        // Controlled correction: reopen FY2, correct with an extra 50
        // expense in FY2, re-close. Retained earnings become 550.
        $svc->reopenFiscalYear($fy2->fresh(), $owner);
        $this->assertSame(FiscalYear::OPEN, $fy2->fresh()->status);
        $this->assertSame('800.00', $this->glBalance($tenant, '3020'));
        $this->postJournalAt($tenant, $owner, '2026-10-05', [
            ['account_id' => $rent->id, 'debit' => 50, 'credit' => 0],
            ['account_id' => $cash->id, 'debit' => 0, 'credit' => 50],
        ], 'fy2:correction:1');
        $svc->closeFiscalYear($fy2->fresh(), $owner);
        $this->assertSame('550.00', $this->glBalance($tenant, '3020'));
        $this->assertSame(2, JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::CLOSING)->where('status', JournalEntry::POSTED)->count());
    }

    public function test_ensure_fiscal_year_is_idempotent_and_rejects_duplicate_start_date(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $svc = app(AccountingService::class);

        $first = $svc->ensureFiscalYear($tenant);
        $second = $svc->ensureFiscalYear($tenant);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, FiscalYear::where('tenant_id', $tenant->id)->count());
        $this->assertSame(12, AccountingPeriod::where('tenant_id', $tenant->id)->where('fiscal_year_id', $first->id)->count());

        try {
            $svc->createFiscalYear($tenant, $owner, [
                'name' => 'Duplicate FY', 'start_date' => $first->start_date->toDateString(),
                'end_date' => $first->end_date->toDateString(),
            ]);
            $this->fail('Duplicate fiscal-year start date was allowed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('start_date', $e->errors());
        }
        $this->assertSame(1, FiscalYear::where('tenant_id', $tenant->id)->count());
    }

    // ------------------------------------------------------------------
    // 4. Branch balance sheet policy
    // ------------------------------------------------------------------

    public function test_branch_balance_sheet_discloses_unallocated_equity(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $svc = app(JournalService::class);
        // Shared (unallocated) capital: no branch on either line.
        $svc->postOnce($tenant, $owner, [
            'entry_date' => now()->toDateString(), 'description' => 'Capital',
            'lines' => [
                ['account_id' => $this->account($tenant, '1010')->id, 'debit' => 50000, 'credit' => 0],
                ['account_id' => $this->account($tenant, '3010')->id, 'debit' => 0, 'credit' => 50000],
            ],
        ], 'branch:capital:1');

        $bs = app(FinancialReportService::class)->balanceSheet($tenant, $owner, ['branch_id' => $branch->id]);
        $this->assertFalse($bs['branch_complete']);
        $this->assertSame('50000.00', $bs['unallocated']['assets']);
        $this->assertSame('50000.00', $bs['unallocated']['equity']);
        $this->assertSame('0.00', $bs['assets']);
        $this->assertFalse($bs['balanced']);

        // Tenant-wide balance sheet remains complete and balanced.
        $whole = app(FinancialReportService::class)->balanceSheet($tenant, $owner, []);
        $this->assertTrue($whole['balanced']);
        $this->assertTrue($whole['branch_complete']);
    }

    public function test_fully_allocated_branch_balance_sheet_balances(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $svc = app(JournalService::class);
        $svc->postOnce($tenant, $owner, [
            'branch_id' => $branch->id, 'entry_date' => now()->toDateString(), 'description' => 'Branch sale',
            'lines' => [
                ['account_id' => $this->account($tenant, '1010')->id, 'branch_id' => $branch->id, 'debit' => 1000, 'credit' => 0],
                ['account_id' => $this->account($tenant, '4010')->id, 'branch_id' => $branch->id, 'debit' => 0, 'credit' => 1000],
            ],
        ], 'branch:alloc:1');

        $bs = app(FinancialReportService::class)->balanceSheet($tenant, $owner, ['branch_id' => $branch->id]);
        $this->assertTrue($bs['branch_complete']);
        $this->assertTrue($bs['balanced']);
        $this->assertSame('1000.00', $bs['assets']);
        $this->assertSame('1000.00', $bs['current_profit']);
    }

    // ------------------------------------------------------------------
    // 5. Chart of accounts posting rules
    // ------------------------------------------------------------------

    public function test_group_and_inactive_accounts_reject_posting(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $svc = app(JournalService::class);
        $group = $this->account($tenant, '1000');
        $this->assertFalse($group->is_postable);

        try {
            $svc->createDraft($tenant, $owner, [
                'entry_date' => now()->toDateString(), 'description' => 'Bad',
                'lines' => [
                    ['account_id' => $group->id, 'debit' => 100, 'credit' => 0],
                    ['account_id' => $this->account($tenant, '3010')->id, 'debit' => 0, 'credit' => 100],
                ],
            ]);
            $this->fail('Posting to a group account was allowed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account', $e->errors());
        }
        foreach (['2000', '3000', '4000', '5000'] as $code) {
            $this->assertFalse($this->account($tenant, $code)->is_postable);
        }

        // Inactive leaf account rejects posting; the control account 1010 still posts.
        $custom = app(AccountingService::class)->createAccount($tenant, $owner, [
            'code' => '1061', 'name' => 'Petty Cash 2', 'type' => 'asset', 'normal_balance' => 'debit',
        ]);
        app(AccountingService::class)->updateAccount($custom, $owner, ['is_active' => false]);
        try {
            $svc->createDraft($tenant, $owner, [
                'entry_date' => now()->toDateString(), 'description' => 'Bad',
                'lines' => [
                    ['account_id' => $custom->id, 'debit' => 100, 'credit' => 0],
                    ['account_id' => $this->account($tenant, '3010')->id, 'debit' => 0, 'credit' => 100],
                ],
            ]);
            $this->fail('Posting to an inactive account was allowed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account', $e->errors());
        }

        $ok = $svc->postOnce($tenant, $owner, [
            'entry_date' => now()->toDateString(), 'description' => 'Good',
            'lines' => [
                ['account_id' => $this->account($tenant, '1010')->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->account($tenant, '3010')->id, 'debit' => 0, 'credit' => 100],
            ],
        ], 'postable:ok:1');
        $this->assertSame(JournalEntry::POSTED, $ok->status);
    }

    // ------------------------------------------------------------------
    // 6. Existing tenant initialization
    // ------------------------------------------------------------------

    public function test_initialize_accounting_is_idempotent_and_preserves_custom_data(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $svc = app(AccountingService::class);

        // A manual journal and a custom account/mapping that must survive.
        app(JournalService::class)->postOnce($tenant, $owner, [
            'entry_date' => now()->toDateString(), 'description' => 'Pre-existing',
            'lines' => [
                ['account_id' => $this->account($tenant, '1010')->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->account($tenant, '3010')->id, 'debit' => 0, 'credit' => 100],
            ],
        ], 'init:existing:1');
        $custom = $svc->createAccount($tenant, $owner, [
            'code' => '1099', 'name' => 'Custom Till', 'type' => 'asset', 'normal_balance' => 'debit',
        ]);
        $svc->setMapping($tenant, $owner, 'cash', $this->account($tenant, '1020')->id);

        // Simulate a pre-Phase 6 tenant: remove defaults (but keep the journal).
        Account::where('tenant_id', $tenant->id)->where('code', '5090')->delete();
        CashBankAccount::where('tenant_id', $tenant->id)->delete();
        ExpenseCategory::where('tenant_id', $tenant->id)->delete();
        TaxRate::where('tenant_id', $tenant->id)->delete();
        \App\Models\AccountMapping::where('tenant_id', $tenant->id)->where('key', 'vat_payable')->delete();

        $first = $svc->initializeAccounting($tenant, $owner);
        $this->assertSame(1, $first['accounts']);
        $this->assertSame(2, $first['cash_bank_accounts']);
        $this->assertSame(7, $first['expense_categories']);
        $this->assertSame(1, $first['tax_rates']);
        $this->assertSame(36 + 1, Account::where('tenant_id', $tenant->id)->count()); // 36 defaults + 1 custom
        $this->assertSame('Custom Till', $custom->fresh()->name);
        $this->assertSame($this->account($tenant, '1020')->id, \App\Models\AccountMapping::where('tenant_id', $tenant->id)->where('key', 'cash')->where('branch_id', 0)->first()->account_id);
        $this->assertSame('100.00', $this->glBalance($tenant, '1010'));
        $this->assertSame(1, JournalEntry::where('tenant_id', $tenant->id)->count());

        // Second run creates nothing.
        $second = $svc->initializeAccounting($tenant, $owner);
        $this->assertSame(['accounts' => 0, 'cash_bank_accounts' => 0, 'expense_categories' => 0, 'tax_rates' => 0], $second);
        $this->assertSame(36 + 1, Account::where('tenant_id', $tenant->id)->count());
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'accounting.initialized')->exists());
    }

    public function test_init_accounting_artisan_command(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        CashBankAccount::where('tenant_id', $tenant->id)->delete();

        $exit = Artisan::call('bikrify:init-accounting', ['--tenant' => $tenant->id]);
        $this->assertSame(0, $exit);
        $this->assertSame(2, CashBankAccount::where('tenant_id', $tenant->id)->count());

        $exit = Artisan::call('bikrify:init-accounting', ['--tenant' => $tenant->id]);
        $this->assertSame(0, $exit);
        $this->assertSame(2, CashBankAccount::where('tenant_id', $tenant->id)->count());
    }
}
