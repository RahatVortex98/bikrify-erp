<?php

namespace Tests\Feature;

use App\Livewire\Tenant\PosTerminal;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SerialNumber;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CustomerService;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\RegisterService;
use App\Services\ReportService;
use App\Services\SaleService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SalesPosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function setupTenant(string $plan = 'sme', string $email = 'owner@example.test'): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => $email, 'password' => 'secret-password',
            'business_name' => 'Sales Shop', 'industry_slug' => 'general_retail', 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->first();
        $warehouse = $branch->warehouses()->first();

        return [$tenant, $owner->fresh(), $branch, $warehouse];
    }

    private function makeProduct(Tenant $tenant, User $owner, array $overrides = []): Product
    {
        return app(ProductService::class)->createProduct($tenant, $owner, array_merge([
            'name' => 'Widget', 'sku' => 'WDG-1', 'purchase_price' => 100, 'selling_price' => 150,
        ], $overrides));
    }

    private function stock(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, array $lines, ?string $key = null): void
    {
        app(InventoryService::class)->openingStock($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => $lines, 'idempotency_key' => $key,
        ]);
    }

    private function checkoutData(Branch $branch, Warehouse $warehouse, array $lines, array $payments = [], array $extra = []): array
    {
        return array_merge([
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => $lines, 'payments' => $payments,
        ], $extra);
    }

    private function balance(Tenant $tenant, Branch $branch, Warehouse $warehouse, Product $product, int $variantId = 0, int $batchId = 0): ?StockBalance
    {
        return StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->where('variant_id', $variantId)->where('batch_id', $batchId)->first();
    }

    private function available(Tenant $tenant, Branch $branch, Warehouse $warehouse, Product $product, int $variantId = 0, int $batchId = 0): float
    {
        $balance = $this->balance($tenant, $branch, $warehouse, $product, $variantId, $batchId);

        return $balance ? $balance->availableQuantity() : 0.0;
    }

    // ------------------------------------------------------------------
    // Checkout, pricing, payments
    // ------------------------------------------------------------------

    public function test_checkout_deducts_stock_and_computes_totals_server_side(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        // A tampered client-side price must be ignored: the line carries
        // no price input at all, and totals come from master data.
        $sale = app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 1, 'selling_price' => 1],
        ], [['payment_method' => 'cash', 'amount' => 330]]));

        $this->assertSame(Sale::COMPLETED, $sale->status);
        $this->assertSame('330.00', (string) $sale->grand_total);
        $this->assertSame('300.00', (string) $sale->subtotal);
        $this->assertSame('30.00', (string) $sale->tax_total);
        $this->assertSame('0.00', (string) $sale->due);
        $this->assertSame(8.0, $this->available($tenant, $branch, $warehouse, $product));
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', StockMovement::SALE_OUT)->count());
        $this->assertSame('100.0000', (string) $sale->items->first()->unit_cost);
    }

    public function test_discounts_and_invoice_discount_and_tax_math(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['tax_percent' => 5]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $sale = app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2, 'discount_amount' => 50],
        ], [['payment_method' => 'card', 'amount' => 241.5]], ['invoice_discount' => 20]));

        // Gross 300 - line discount 50 - invoice discount 20 = 230; tax 5% = 11.50; total 241.50.
        $this->assertSame('300.00', (string) $sale->subtotal);
        $this->assertSame('70.00', (string) $sale->discount_total);
        $this->assertSame('11.50', (string) $sale->tax_total);
        $this->assertSame('241.50', (string) $sale->grand_total);
    }

    public function test_split_and_partial_payments_and_dues_collection(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $customer = app(CustomerService::class)->createCustomer($tenant, $owner, ['name' => 'Rina']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $sale = app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [
            ['payment_method' => 'cash', 'amount' => 100],
            ['payment_method' => 'bkash', 'amount' => 100],
        ], ['customer_id' => $customer->id]));

        $this->assertSame('100.00', (string) $sale->due);
        $this->assertSame(2, $sale->payments()->count());
        $this->assertSame(100.0, app(CustomerService::class)->duesBalance($tenant, $customer));

        app(SaleService::class)->recordPayment($sale, $owner, ['payment_method' => 'nagad', 'amount' => 100, 'idempotency_key' => 'pay-1']);
        $this->assertSame('0.00', (string) $sale->fresh()->due);
        $this->assertSame(0.0, app(CustomerService::class)->duesBalance($tenant, $customer->fresh()));
    }

    public function test_overpayment_rejected_except_cash_change(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $customer = app(CustomerService::class)->createCustomer($tenant, $owner, ['name' => 'Rina']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'card', 'amount' => 200]], ['customer_id' => $customer->id]));
    }

    public function test_cash_over_tender_records_change(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $sale = app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 500]]));

        $this->assertSame('150.00', (string) $sale->paid);
        $this->assertSame('350.00', (string) $sale->change_due);
    }

    public function test_walk_in_sale_must_be_paid_in_full(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 50]]));
    }

    public function test_credit_limit_enforced(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $customer = app(CustomerService::class)->createCustomer($tenant, $owner, ['name' => 'Rina', 'credit_limit' => 200]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [], ['customer_id' => $customer->id]));
    }

    public function test_tiered_and_customer_specific_pricing(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $customer = app(CustomerService::class)->createCustomer($tenant, $owner, ['name' => 'Wholesaler']);
        $product->priceTiers()->create(['tenant_id' => $tenant->id, 'variant_id' => 0, 'min_quantity' => 10, 'price' => 120]);
        app(CustomerService::class)->setSpecialPrice($tenant, $owner, $customer, ['product_id' => $product->id, 'price' => 110]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 50, 'unit_cost' => 100]]);

        $svc = app(SaleService::class);
        // Customer price wins over the tier.
        $sale = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 12],
        ], [['payment_method' => 'cash', 'amount' => 1320]], ['customer_id' => $customer->id]));
        $this->assertSame('1320.00', (string) $sale->grand_total);

        // Without the customer, the tier price applies at 12 units.
        $sale2 = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 12],
        ], [['payment_method' => 'cash', 'amount' => 1440]]));
        $this->assertSame('1440.00', (string) $sale2->grand_total);
    }

    public function test_variant_sale_uses_variant_price(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Shirt', 'sku' => 'SHT-1']);
        $variant = $product->variants()->create([
            'tenant_id' => $tenant->id, 'name' => 'Large / Red', 'sku' => 'SHT-1-L-R',
            'selling_price' => 250, 'purchase_price' => 150,
        ]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 5, 'unit_cost' => 150]]);

        $sale = app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 250]]));

        $this->assertSame('250.00', (string) $sale->grand_total);
        $this->assertSame(4.0, $this->available($tenant, $branch, $warehouse, $product, $variant->id));
    }

    public function test_unit_conversion_deducts_base_quantity(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('sme');
        $pcs = \App\Models\Unit::where('tenant_id', $tenant->id)->where('name', 'pcs')->first()
            ?? \App\Models\Unit::create(['tenant_id' => $tenant->id, 'name' => 'pcs', 'symbol' => 'pc', 'is_active' => true]);
        $carton = \App\Models\Unit::create(['tenant_id' => $tenant->id, 'name' => 'carton', 'symbol' => 'ctn', 'base_unit_id' => $pcs->id, 'conversion_factor' => 24, 'is_active' => true]);
        $product = $this->makeProduct($tenant, $owner, ['unit_id' => $pcs->id]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 100, 'unit_cost' => 10]]);

        $sale = app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'unit_id' => $carton->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 7200]]));

        $this->assertSame('48.0000', (string) $sale->items->first()->base_quantity);
        $this->assertSame(52.0, $this->available($tenant, $branch, $warehouse, $product));
    }

    // ------------------------------------------------------------------
    // Inventory integration: FEFO, expiry, serials
    // ------------------------------------------------------------------

    public function test_fefo_allocates_earliest_expiry_first_and_blocks_expired(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('professional', 'owner@example.test');
        $product = $this->makeProduct($tenant, $owner, ['track_batch' => true, 'is_perishable' => true]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100, 'batch_number' => 'B-LATE', 'expiry_date' => now()->addMonths(6)->toDateString()],
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100, 'batch_number' => 'B-EARLY', 'expiry_date' => now()->addMonth()->toDateString()],
        ]);

        $sale = app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 6],
        ], [['payment_method' => 'cash', 'amount' => 900]]));

        $movements = StockMovement::where('tenant_id', $tenant->id)->where('reference_id', $sale->id)
            ->where('movement_type', StockMovement::SALE_OUT)->orderBy('id')->get();
        $early = Batch::where('batch_number', 'B-EARLY')->first();
        $late = Batch::where('batch_number', 'B-LATE')->first();
        $this->assertSame($early->id, (int) $movements[0]->batch_id);
        $this->assertSame(5.0, (float) $movements[0]->quantity);
        $this->assertSame($late->id, (int) $movements[1]->batch_id);
        $this->assertSame(1.0, (float) $movements[1]->quantity);

        // An expired batch can never be sold explicitly either.
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 100, 'batch_number' => 'B-OLD', 'expiry_date' => now()->addMonth()->toDateString()],
        ], 'expired-batch-stock');
        $old = Batch::where('batch_number', 'B-OLD')->first();
        $old->update(['expiry_date' => now()->subDay()->toDateString()]);
        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'batch_id' => $old->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 150]]));
    }

    public function test_serial_sale_marks_sold_and_sets_warranty(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('professional');
        $product = $this->makeProduct($tenant, $owner, ['track_serial' => true, 'warranty_months' => 12]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 50000, 'serials' => ['IMEI-1', 'IMEI-2']],
        ]);

        $sale = app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1, 'serials' => ['IMEI-1']],
        ], [['payment_method' => 'card', 'amount' => 150]]));

        $serial = SerialNumber::where('serial_number', 'IMEI-1')->first();
        $this->assertSame(SerialNumber::SOLD, $serial->status);
        $this->assertNotNull($serial->sold_at);
        $this->assertNotNull($serial->warranty_expires_at);
        $this->assertSame(SerialNumber::IN_STOCK, SerialNumber::where('serial_number', 'IMEI-2')->first()->status);

        // A serial that was never stocked cannot be sold.
        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1, 'serials' => ['IMEI-FAKE']],
        ], [['payment_method' => 'card', 'amount' => 150]]));
    }

    public function test_oversell_rejected_when_negative_stock_disabled(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 100]]);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 3],
        ], [['payment_method' => 'cash', 'amount' => 450]]));
    }

    public function test_duplicate_checkout_submission_deducts_once(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $data = $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 300]], ['idempotency_key' => 'dup-checkout-1']);

        $first = $svc->checkout($tenant, $owner, $data);
        $second = $svc->checkout($tenant, $owner, $data);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Sale::where('tenant_id', $tenant->id)->count());
        $this->assertSame(3.0, $this->available($tenant, $branch, $warehouse, $product));
        $this->assertSame(1, SalePayment::where('tenant_id', $tenant->id)->count());
    }

    public function test_second_checkout_after_stock_runs_out_is_rejected(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $data = $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 300]]);

        $svc->checkout($tenant, $owner, $data);
        $this->expectException(ValidationException::class);
        $svc->checkout($tenant, $owner, $data);
        $this->assertSame(0.0, $this->available($tenant, $branch, $warehouse, $product));
    }

    // ------------------------------------------------------------------
    // Cancellation, returns, exchanges
    // ------------------------------------------------------------------

    public function test_cancel_sale_reverses_stock_and_preserves_invoice(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $sale = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 300]]));
        $this->assertSame(3.0, $this->available($tenant, $branch, $warehouse, $product));

        $cancelled = $svc->cancelSale($sale, $owner, 'Customer changed mind');
        $this->assertSame(Sale::CANCELLED, $cancelled->status);
        $this->assertSame(5.0, $this->available($tenant, $branch, $warehouse, $product));
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', StockMovement::RETURN_IN)->count());
        // History is preserved: the original sale row and its sale_out movement still exist.
        $this->assertSame(1, Sale::where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', StockMovement::SALE_OUT)->count());

        $this->expectException(ValidationException::class);
        $svc->cancelSale($cancelled->fresh(), $owner, 'Again');
    }

    public function test_partial_return_restocks_and_reduces_dues_with_cash_refund(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $customer = app(CustomerService::class)->createCustomer($tenant, $owner, ['name' => 'Rina']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $sale = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 4],
        ], [['payment_method' => 'cash', 'amount' => 600]], ['customer_id' => $customer->id]));
        $this->assertSame(6.0, $this->available($tenant, $branch, $warehouse, $product));

        $item = $sale->items->first();
        $return = $svc->returnSale($sale, $owner, [
            'lines' => [['sale_item_id' => $item->id, 'quantity' => 1, 'restock' => true]],
            'reason' => 'Defective', 'refund_method' => 'cash', 'idempotency_key' => 'ret-1',
        ]);

        $this->assertSame('150.00', (string) $return->total_value);
        $this->assertSame('150.00', (string) $return->refund_amount);
        $this->assertSame(7.0, $this->available($tenant, $branch, $warehouse, $product));
        $sale = $sale->fresh();
        $this->assertSame('450.00', (string) $sale->paid);
        $this->assertSame('0.00', (string) $sale->due);
        $this->assertSame('150.00', (string) $sale->returned_total);

        // Replaying the return with the same key returns the original record.
        $replayed = $svc->returnSale($sale->fresh(), $owner, [
            'lines' => [['sale_item_id' => $item->id, 'quantity' => 1, 'restock' => true]],
            'reason' => 'Defective', 'refund_method' => 'cash', 'idempotency_key' => 'ret-1',
        ]);
        $this->assertSame($return->id, $replayed->id);
        $this->assertSame(7.0, $this->available($tenant, $branch, $warehouse, $product));
    }

    public function test_full_return_marks_sale_returned_and_damaged_goods_stay_out(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $sale = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 300]]));
        $item = $sale->items->first();
        $svc->returnSale($sale, $owner, [
            'lines' => [['sale_item_id' => $item->id, 'quantity' => 2, 'restock' => false, 'inspection_notes' => 'Damaged']],
            'reason' => 'Broken', 'refund_method' => 'cash',
        ]);

        $this->assertSame(Sale::RETURNED, $sale->fresh()->status);
        $this->assertSame(3.0, $this->available($tenant, $branch, $warehouse, $product));
    }

    public function test_return_with_store_credit_and_credit_spent_on_next_sale(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $customer = app(CustomerService::class)->createCustomer($tenant, $owner, ['name' => 'Rina']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $sale = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 150]], ['customer_id' => $customer->id]));
        $svc->returnSale($sale, $owner, [
            'lines' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true]],
            'reason' => 'Changed mind', 'refund_method' => 'store_credit',
        ]);
        $this->assertSame(150.0, app(CustomerService::class)->storeCreditBalance($tenant, $customer->fresh()));

        $sale2 = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'store_credit', 'amount' => 150]], ['customer_id' => $customer->id]));
        $this->assertSame('0.00', (string) $sale2->due);
        $this->assertSame(0.0, app(CustomerService::class)->storeCreditBalance($tenant, $customer->fresh()));
    }

    public function test_serial_return_restocks_the_same_serial(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('professional');
        $product = $this->makeProduct($tenant, $owner, ['track_serial' => true]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 50000, 'serials' => ['IMEI-9']],
        ]);
        $svc = app(SaleService::class);
        $sale = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1, 'serials' => ['IMEI-9']],
        ], [['payment_method' => 'card', 'amount' => 150]]));
        $svc->returnSale($sale, $owner, [
            'lines' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true, 'serials' => ['IMEI-9']]],
            'reason' => 'Faulty', 'refund_method' => 'card',
        ]);
        $this->assertSame(SerialNumber::IN_STOCK, SerialNumber::where('serial_number', 'IMEI-9')->first()->status);

        // A serial that was not sold on this invoice cannot be returned against it.
        $this->expectException(ValidationException::class);
        $svc->returnSale($sale->fresh(), $owner, [
            'lines' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true, 'serials' => ['IMEI-OTHER']]],
            'reason' => 'Faulty', 'refund_method' => 'card',
        ]);
    }

    public function test_exchange_returns_old_and_sells_replacement(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $old = $this->makeProduct($tenant, $owner, ['name' => 'Old', 'sku' => 'OLD-1']);
        $new = $this->makeProduct($tenant, $owner, ['name' => 'New', 'sku' => 'NEW-1', 'selling_price' => 200]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $old->id, 'quantity' => 5, 'unit_cost' => 100],
            ['product_id' => $new->id, 'quantity' => 5, 'unit_cost' => 120],
        ]);
        $svc = app(SaleService::class);
        $sale = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $old->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 150]]));

        $result = $svc->exchangeSale($sale, $owner, [
            'lines' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true]],
            'reason' => 'Exchange',
        ], [
            'lines' => [['product_id' => $new->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 50]],
        ]);

        $this->assertSame($result['sale']->id, $result['return']->exchange_sale_id);
        $this->assertSame($sale->id, $result['sale']->exchanged_from_id);
        $this->assertSame(5.0, $this->available($tenant, $branch, $warehouse, $old));
        $this->assertSame(4.0, $this->available($tenant, $branch, $warehouse, $new));
        $this->assertSame('0.00', (string) $result['sale']->fresh()->due);
    }

    // ------------------------------------------------------------------
    // Hold / resume, registers, reports
    // ------------------------------------------------------------------

    public function test_held_cart_reserves_stock_and_completion_releases_then_deducts(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $held = $svc->createDraftSale($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 3],
        ]), Sale::HELD);
        $this->assertSame(2.0, $this->available($tenant, $branch, $warehouse, $product));
        $this->assertSame(5.0, (float) $this->balance($tenant, $branch, $warehouse, $product)->quantity);

        $completed = $svc->completeSale($held, $owner, ['payments' => [['payment_method' => 'cash', 'amount' => 450]]]);
        $this->assertSame(Sale::COMPLETED, $completed->status);
        $this->assertSame(2.0, (float) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        $this->assertSame(2.0, $this->available($tenant, $branch, $warehouse, $product));
        $this->assertSame(0, DB::table('stock_reservations')->where('status', 'active')->count());

        // Cancelling a held cart releases its reservation without touching stock.
        $held2 = $svc->createDraftSale($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ]), Sale::HELD);
        $this->assertSame(1.0, $this->available($tenant, $branch, $warehouse, $product));
        $svc->cancelDraftSale($held2, $owner);
        $this->assertSame(2.0, $this->available($tenant, $branch, $warehouse, $product));
    }

    public function test_duplicate_open_register_rejected(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $registers = app(RegisterService::class);
        $registers->openSession($tenant, $owner, ['branch_id' => $branch->id, 'opening_cash' => 1000]);

        $this->expectException(ValidationException::class);
        $registers->openSession($tenant, $owner, ['branch_id' => $branch->id, 'opening_cash' => 500]);
    }

    public function test_register_cash_sales_flow_to_expected_closing(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $registers = app(RegisterService::class);
        $registers->openSession($tenant, $owner, ['branch_id' => $branch->id, 'opening_cash' => 1000]);

        app(SaleService::class)->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 150]]));

        $session = $registers->currentSession($tenant, $owner, $branch->id);
        $this->assertSame(1150.0, $registers->expectedCash($session));
        $registers->recordMovement($session, $owner, ['type' => 'expense', 'amount' => 50, 'notes' => 'Cleaning']);
        $this->assertSame(1100.0, $registers->expectedCash($session->fresh()));

        $closed = $registers->closeSession($session->fresh(), $owner, ['counted_cash' => 1090]);
        $this->assertSame('1100.00', (string) $closed->expected_cash);
        $this->assertSame('-10.00', (string) $closed->difference);
    }

    public function test_reports_revenue_gross_profit_and_dues(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $customer = app(CustomerService::class)->createCustomer($tenant, $owner, ['name' => 'Rina']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ], [['payment_method' => 'cash', 'amount' => 200]], ['customer_id' => $customer->id]));

        $reports = app(ReportService::class);
        $summary = $reports->grossProfitSummary($tenant, $owner, []);
        $this->assertSame(300.0, $summary['revenue']);
        $this->assertSame(200.0, $summary['cogs']);
        $this->assertSame(100.0, $summary['gross_profit']);
        $daily = $reports->dailySales($tenant, $owner, []);
        $this->assertCount(1, $daily);
        $this->assertSame(300.0, $daily[0]['revenue']);
        $dues = $reports->outstandingDues($tenant, $owner, []);
        $this->assertCount(1, $dues['customers']);
        $this->assertSame(100.0, $dues['customers'][0]['outstanding_dues']);
        $payments = $reports->paymentMethodBreakdown($tenant, $owner, []);
        $this->assertSame('cash', $payments[0]['method']);
        $this->assertSame(200.0, $payments[0]['net']);
    }

    public function test_pos_terminal_checkout_via_livewire(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['barcode' => '8901234567890']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100]]);
        $this->actingAs($owner);

        $component = Livewire::test(PosTerminal::class)
            ->set('search', '8901234567890')
            ->call('scanBarcode');
        $component->assertSet('lines.0.product_id', $product->id);
        $component->set('payments.0.amount', '150')->call('checkout');
        $component->assertHasNoErrors();

        $this->assertSame(1, Sale::where('tenant_id', $tenant->id)->where('status', Sale::COMPLETED)->count());
        $this->assertSame(4.0, $this->available($tenant, $branch, $warehouse, $product));
    }

    public function test_audit_log_records_sale_completion_and_return(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100]]);
        $svc = app(SaleService::class);
        $sale = $svc->checkout($tenant, $owner, $this->checkoutData($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1],
        ], [['payment_method' => 'cash', 'amount' => 150]]));
        $svc->returnSale($sale, $owner, [
            'lines' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true]],
            'reason' => 'Return', 'refund_method' => 'cash',
        ]);

        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'sale.completed')->exists());
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'sale.returned')->exists());
    }
}
