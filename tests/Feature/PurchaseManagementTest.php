<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReceipt;
use App\Models\SerialNumber;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SupplierService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PurchaseManagementTest extends TestCase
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
            'business_name' => 'Purchase Shop', 'industry_slug' => 'general_retail', 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->first();
        $warehouse = $branch->warehouses()->first();

        return [$tenant, $owner->fresh(), $branch, $warehouse];
    }

    private function makeSupplier(Tenant $tenant, User $owner, array $overrides = []): Supplier
    {
        return app(SupplierService::class)->createSupplier($tenant, $owner, array_merge([
            'name' => 'Acme Supplies', 'phone' => '01700000000', 'opening_balance' => 0,
        ], $overrides));
    }

    private function makeProduct(Tenant $tenant, User $owner, array $overrides = []): Product
    {
        return app(ProductService::class)->createProduct($tenant, $owner, array_merge([
            'name' => 'Widget', 'sku' => 'WDG-1', 'purchase_price' => 100, 'selling_price' => 150,
        ], $overrides));
    }

    private function poData(Supplier $supplier, Branch $branch, Warehouse $warehouse, array $lines): array
    {
        return [
            'supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'order_date' => now()->toDateString(), 'lines' => $lines,
        ];
    }

    private function balance(Tenant $tenant, Branch $branch, Warehouse $warehouse, Product $product, int $variantId = 0, int $batchId = 0): ?StockBalance
    {
        return StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->where('variant_id', $variantId)->where('batch_id', $batchId)->first();
    }

    private function orderedPurchase(Tenant $tenant, User $owner, Supplier $supplier, Branch $branch, Warehouse $warehouse, array $lines): Purchase
    {
        $svc = app(PurchaseService::class);
        $purchase = $svc->createPurchase($tenant, $owner, $this->poData($supplier, $branch, $warehouse, $lines));

        return $svc->orderPurchase($purchase, $owner);
    }

    public function test_supplier_code_auto_generated_and_unique_per_tenant(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner, ['code' => 'SUP-77']);
        $this->assertSame('SUP-77', $supplier->code);

        $auto = $this->makeSupplier($tenant, $owner, ['name' => 'Second Supplier']);
        $this->assertNotEmpty($auto->code);
        $this->assertStringStartsWith('SUP-', $auto->code);

        try {
            $this->makeSupplier($tenant, $owner, ['name' => 'Copy', 'code' => 'sup-77']);
            $this->fail('Duplicate supplier code (case-insensitive) was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
        }
    }

    public function test_purchase_create_computes_totals_and_reference(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);

        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, $this->poData($supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100, 'discount_amount' => 50, 'tax_percent' => 10],
        ]));

        $this->assertSame(Purchase::DRAFT, $purchase->status);
        $this->assertStringStartsWith('PO-', $purchase->reference);
        // Gross 1000, discount 50, net 950, tax 95, total 1045.
        $this->assertSame('1000.00', (string) $purchase->subtotal);
        $this->assertSame('50.00', (string) $purchase->discount_total);
        $this->assertSame('95.00', (string) $purchase->tax_total);
        $this->assertSame('1045.00', (string) $purchase->grand_total);
        $this->assertCount(1, $purchase->items);
    }

    public function test_purchase_create_rejects_bad_lines(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);

        // Duplicate product line.
        $this->expectException(ValidationException::class);
        $svc->createPurchase($tenant, $owner, $this->poData($supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10],
            ['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 10],
        ]));
    }

    public function test_purchase_create_rejects_inactive_product_and_over_discount(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $inactive = $this->makeProduct($tenant, $owner, ['name' => 'Old', 'sku' => 'OLD-1', 'status' => 'inactive']);
        $svc = app(PurchaseService::class);

        try {
            $svc->createPurchase($tenant, $owner, $this->poData($supplier, $branch, $warehouse, [
                ['product_id' => $inactive->id, 'quantity' => 1, 'unit_cost' => 10],
            ]));
            $this->fail('Inactive product was orderable.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $product = $this->makeProduct($tenant, $owner);
        try {
            $svc->createPurchase($tenant, $owner, $this->poData($supplier, $branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10, 'discount_amount' => 50],
            ]));
            $this->fail('Discount above gross was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_order_cancel_and_edit_rules(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);

        $purchase = $svc->createPurchase($tenant, $owner, $this->poData($supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
        ]));
        $svc->orderPurchase($purchase, $owner);
        $this->assertSame(Purchase::ORDERED, $purchase->fresh()->status);

        // Ordered POs cannot be edited.
        try {
            $svc->updatePurchase($purchase->fresh(), $owner, $this->poData($supplier, $branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 9, 'unit_cost' => 100],
            ]));
            $this->fail('Ordered PO was editable.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $cancelled = $svc->cancelPurchase($purchase->fresh(), $owner);
        $this->assertSame(Purchase::CANCELLED, $cancelled->status);

        // Cancelled POs cannot receive or be paid.
        try {
            $svc->receivePurchase($cancelled, $owner, ['lines' => []]);
            $this->fail('Cancelled PO received goods.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_receive_partial_then_full_updates_stock_and_status(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        $item = $purchase->items()->first();

        $svc->receivePurchase($purchase, $owner, ['lines' => [
            ['purchase_item_id' => $item->id, 'quantity' => 4, 'unit_cost' => 100],
        ]]);
        $this->assertSame(Purchase::PARTIALLY_RECEIVED, $purchase->fresh()->status);
        $this->assertSame('4.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);

        $svc->receivePurchase($purchase->fresh(), $owner, ['lines' => [
            ['purchase_item_id' => $item->id, 'quantity' => 6, 'unit_cost' => 110],
        ]]);
        $this->assertSame(Purchase::RECEIVED, $purchase->fresh()->status);
        $balance = $this->balance($tenant, $branch, $warehouse, $product);
        $this->assertSame('10.0000', (string) $balance->quantity);
        // Weighted average: (4*100 + 6*110) / 10 = 106.
        $this->assertSame('106.0000', (string) $balance->average_cost);

        $movement = StockMovement::where('tenant_id', $tenant->id)->where('movement_type', StockMovement::PURCHASE_IN)->first();
        $this->assertSame(PurchaseReceipt::class, $movement->reference_type);
        $this->assertNotNull($movement->reference_id);
    }

    public function test_receive_creates_batch_with_supplier_and_blocks_expired(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Syrup', 'sku' => 'SYR-1', 'track_batch' => true]);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 50],
        ]);
        $item = $purchase->items()->first();

        $receipt = $svc->receivePurchase($purchase, $owner, ['lines' => [[
            'purchase_item_id' => $item->id, 'quantity' => 5, 'unit_cost' => 50,
            'batch_number' => 'B-100', 'expiry_date' => now()->addYear()->toDateString(),
        ]]]);
        $batch = Batch::where('tenant_id', $tenant->id)->where('batch_number', 'B-100')->first();
        $this->assertNotNull($batch);
        $this->assertSame($supplier->id, $batch->supplier_id);
        $this->assertSame($batch->id, $receipt->items()->first()->batch_id);

        // Expired batch receipt is rejected and posts nothing.
        $purchase2 = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 50],
        ]);
        $item2 = $purchase2->items()->first();
        try {
            $svc->receivePurchase($purchase2, $owner, ['lines' => [[
                'purchase_item_id' => $item2->id, 'quantity' => 5, 'unit_cost' => 50,
                'batch_number' => 'B-OLD', 'expiry_date' => now()->subDay()->toDateString(),
            ]]]);
            $this->fail('Expired batch was received.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertSame(0, $purchase2->receipts()->count());
    }

    public function test_receive_over_quantity_blocked(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 100],
        ]);
        $item = $purchase->items()->first();

        try {
            $svc->receivePurchase($purchase, $owner, ['lines' => [
                ['purchase_item_id' => $item->id, 'quantity' => 4, 'unit_cost' => 100],
            ]]);
            $this->fail('Over-receipt was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertNull($this->balance($tenant, $branch, $warehouse, $product));
    }

    public function test_receive_idempotent_same_key_posts_once(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
        ]);
        $item = $purchase->items()->first();
        $payload = ['idempotency_key' => 'recv-1', 'lines' => [
            ['purchase_item_id' => $item->id, 'quantity' => 5, 'unit_cost' => 100],
        ]];

        $first = $svc->receivePurchase($purchase, $owner, $payload);
        $second = $svc->receivePurchase($purchase->fresh(), $owner, $payload);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('5.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->count());
    }

    public function test_serial_receive_and_return_marks_returned(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Phone', 'sku' => 'PH-1', 'track_serial' => true, 'warranty_months' => 12]);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 500],
        ]);
        $item = $purchase->items()->first();

        $svc->receivePurchase($purchase, $owner, ['lines' => [[
            'purchase_item_id' => $item->id, 'quantity' => 2, 'unit_cost' => 500,
            'serials' => ['IMEI-1', 'IMEI-2'],
        ]]]);
        $this->assertSame(2, SerialNumber::where('tenant_id', $tenant->id)->where('status', SerialNumber::IN_STOCK)->count());

        // Returning one unit without a serial must fail for serial-tracked goods.
        try {
            $svc->returnPurchase($purchase->fresh(), $owner, ['lines' => [
                ['purchase_item_id' => $item->id, 'quantity' => 1],
            ]]);
            $this->fail('Serial-less return of a serial-tracked product was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $return = $svc->returnPurchase($purchase->fresh(), $owner, ['lines' => [[
            'purchase_item_id' => $item->id, 'quantity' => 1, 'serials' => ['IMEI-1'],
        ]]]);
        $this->assertSame('500.00', (string) $return->total_value);
        $this->assertSame(SerialNumber::RETURNED, SerialNumber::where('serial_number', 'IMEI-1')->first()->status);
        $this->assertSame('1.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
    }

    public function test_return_uses_fefo_and_guards_quantities(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Capsule', 'sku' => 'CAP-1', 'track_batch' => true]);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 20],
        ]);
        $item = $purchase->items()->first();
        $svc->receivePurchase($purchase, $owner, ['lines' => [[
            'purchase_item_id' => $item->id, 'quantity' => 6, 'unit_cost' => 20,
            'batch_number' => 'B-LATE', 'expiry_date' => now()->addMonths(6)->toDateString(),
        ]]]);
        $svc->receivePurchase($purchase->fresh(), $owner, ['lines' => [[
            'purchase_item_id' => $item->id, 'quantity' => 4, 'unit_cost' => 20,
            'batch_number' => 'B-EARLY', 'expiry_date' => now()->addMonth()->toDateString(),
        ]]]);

        // Return 5 without a batch: FEFO takes all 4 from B-EARLY, then 1 from B-LATE.
        $return = $svc->returnPurchase($purchase->fresh(), $owner, ['lines' => [
            ['purchase_item_id' => $item->id, 'quantity' => 5],
        ]]);
        $early = Batch::where('batch_number', 'B-EARLY')->first();
        $late = Batch::where('batch_number', 'B-LATE')->first();
        $this->assertSame('0.0000', (string) $this->balance($tenant, $branch, $warehouse, $product, 0, $early->id)->quantity);
        $this->assertSame('5.0000', (string) $this->balance($tenant, $branch, $warehouse, $product, 0, $late->id)->quantity);
        $this->assertSame(2, $return->items()->count());

        // Cannot return more than received-minus-returned.
        try {
            $svc->returnPurchase($purchase->fresh(), $owner, ['lines' => [
                ['purchase_item_id' => $item->id, 'quantity' => 6],
            ]]);
            $this->fail('Over-return was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_payments_due_guard_and_idempotency(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 100],
        ]);

        try {
            $svc->recordPayment($purchase, $owner, ['amount' => 250, 'payment_method' => 'cash']);
            $this->fail('Overpayment was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $first = $svc->recordPayment($purchase, $owner, ['amount' => 120, 'payment_method' => 'bkash', 'reference' => 'TRX-1', 'idempotency_key' => 'pay-1']);
        $second = $svc->recordPayment($purchase->fresh(), $owner, ['amount' => 120, 'payment_method' => 'bkash', 'reference' => 'TRX-1', 'idempotency_key' => 'pay-1']);
        $this->assertSame($first->id, $second->id);
        $this->assertSame('120.00', (string) $purchase->fresh()->paid_amount);
        $this->assertSame(80.0, $purchase->fresh()->dueAmount());
    }

    public function test_supplier_ledger_computes_balance(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner, ['opening_balance' => 100]);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]);
        $item = $purchase->items()->first();
        $svc->receivePurchase($purchase, $owner, ['lines' => [
            ['purchase_item_id' => $item->id, 'quantity' => 10, 'unit_cost' => 100],
        ]]);
        $svc->returnPurchase($purchase->fresh(), $owner, ['lines' => [
            ['purchase_item_id' => $item->id, 'quantity' => 2],
        ]]);
        $svc->recordPayment($purchase->fresh(), $owner, ['amount' => 300, 'payment_method' => 'cash']);

        // Opening 100 + purchase 1000 - return 200 - payment 300 = 600.
        $ledger = app(SupplierService::class)->ledger($tenant, $supplier->fresh());
        $this->assertSame(600.0, $ledger['balance']);
        $this->assertCount(4, $ledger['entries']);
        $this->assertSame(600.0, app(SupplierService::class)->balanceDue($tenant, $supplier->fresh()));
    }

    public function test_variant_stock_tracked_separately_on_receipt(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Shirt', 'sku' => 'SH-1']);
        $variant = $product->variants()->create([
            'tenant_id' => $tenant->id, 'product_id' => $product->id, 'name' => 'M / Red',
            'sku' => 'SH-1-M-R', 'purchase_price' => 80, 'selling_price' => 120, 'status' => 'active',
        ]);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 3, 'unit_cost' => 80],
        ]);
        $item = $purchase->items()->first();
        $svc->receivePurchase($purchase, $owner, ['lines' => [
            ['purchase_item_id' => $item->id, 'quantity' => 3, 'unit_cost' => 80],
        ]]);

        $this->assertSame('3.0000', (string) $this->balance($tenant, $branch, $warehouse, $product, $variant->id)->quantity);
        $this->assertNull($this->balance($tenant, $branch, $warehouse, $product, 0));
    }

    public function test_audit_log_entries_recorded(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);
        $purchase = $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10],
        ]);
        $svc->recordPayment($purchase, $owner, ['amount' => 10, 'payment_method' => 'cash']);

        $actions = AuditLog::where('tenant_id', $tenant->id)->pluck('action')->all();
        $this->assertContains('purchase.created', $actions);
        $this->assertContains('purchase.ordered', $actions);
        $this->assertContains('purchase.payment', $actions);
        $this->assertContains('supplier.created', $actions);
    }

    public function test_supplier_delete_blocked_with_history(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $this->orderedPurchase($tenant, $owner, $supplier, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10],
        ]);

        try {
            app(SupplierService::class)->deleteSupplier($supplier, $owner);
            $this->fail('Supplier with purchase history was deleted.');
        } catch (ValidationException) {
            $this->assertTrue(Supplier::where('id', $supplier->id)->exists());
        }
    }
}
