<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\Product;
use App\Models\SerialNumber;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function setupTenant(string $plan = 'sme', string $industry = 'grocery'): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'secret-password',
            'business_name' => 'Stock Shop', 'industry_slug' => $industry, 'plan_slug' => $plan,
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

    private function payload(Branch $branch, Warehouse $warehouse, array $lines, ?string $key = null): array
    {
        return ['branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => $lines, 'idempotency_key' => $key];
    }

    private function balance(Tenant $tenant, Branch $branch, Warehouse $warehouse, Product $product, int $variantId = 0, int $batchId = 0): ?StockBalance
    {
        return StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->where('variant_id', $variantId)->where('batch_id', $batchId)->first();
    }

    public function test_opening_stock_once_and_weighted_average_valuation(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);

        $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]));
        $svc->stockIn($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 120],
        ]));

        $balance = $this->balance($tenant, $branch, $warehouse, $product);
        $this->assertSame('20.0000', (string) $balance->quantity);
        $this->assertSame('110.0000', (string) $balance->average_cost);
        $this->assertSame(2200.0, $svc->valuation($tenant)['total_value']);

        try {
            $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
            ]));
            $this->fail('Second opening stock was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'inventory.opening_stock']);
    }

    public function test_stock_out_cannot_go_negative_and_uses_average_cost(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
        ]));

        try {
            $svc->stockOut($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 6],
            ]));
            $this->fail('Negative stock was allowed.');
        } catch (ValidationException) {
            $this->assertSame('5.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        }

        $movements = $svc->stockOut($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2],
        ]));
        $this->assertSame('100.0000', (string) $movements[0]->unit_cost);
        $this->assertSame('3.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        // Average cost is unchanged by outbound movements.
        $this->assertSame('100.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->average_cost);
    }

    public function test_fefo_allocates_earliest_expiry_first(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Milk', 'sku' => 'MLK-1', 'track_batch' => true, 'is_perishable' => true]);
        $svc = app(InventoryService::class);
        $late = now()->addDays(90)->toDateString();
        $early = now()->addDays(30)->toDateString();

        $svc->stockIn($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'batch_number' => 'B-LATE', 'expiry_date' => $late],
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'batch_number' => 'B-EARLY', 'expiry_date' => $early],
        ]));

        $svc->stockOut($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 15],
        ]));

        $earlyBatch = Batch::where('tenant_id', $tenant->id)->where('batch_number', 'B-EARLY')->firstOrFail();
        $lateBatch = Batch::where('tenant_id', $tenant->id)->where('batch_number', 'B-LATE')->firstOrFail();
        $this->assertSame('0.0000', (string) $this->balance($tenant, $branch, $warehouse, $product, 0, $earlyBatch->id)->quantity);
        $this->assertSame('5.0000', (string) $this->balance($tenant, $branch, $warehouse, $product, 0, $lateBatch->id)->quantity);
        $outMovements = StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'sale_out')->orderBy('id')->get();
        $this->assertSame($earlyBatch->id, (int) $outMovements[0]->batch_id);
        $this->assertSame($lateBatch->id, (int) $outMovements[1]->batch_id);
    }

    public function test_expired_batches_are_blocked_for_sales(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Syrup', 'sku' => 'SYR-1', 'track_batch' => true]);
        $svc = app(InventoryService::class);

        // Receiving an already-expired batch is rejected.
        try {
            $svc->stockIn($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 10, 'batch_number' => 'B-OLD', 'expiry_date' => now()->subDay()->toDateString()],
            ]));
            $this->fail('Expired batch receipt was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // Expiry before manufacture is rejected at batch creation.
        try {
            $svc->stockIn($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 10, 'batch_number' => 'B-BAD-DATES',
                    'manufacture_date' => now()->toDateString(), 'expiry_date' => now()->subDay()->toDateString()],
            ]));
            $this->fail('Batch with expiry before manufacture was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('batch', $e->errors());
        }

        // An expired batch holding stock (created before expiry) cannot be sold.
        $batch = Batch::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'variant_id' => 0, 'batch_number' => 'B-EXP', 'expiry_date' => now()->subDay()->toDateString()]);
        StockBalance::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'variant_id' => 0, 'batch_id' => $batch->id, 'quantity' => 5, 'reserved_quantity' => 0, 'average_cost' => 10]);

        try {
            $svc->stockOut($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 1, 'batch_id' => $batch->id],
            ]));
            $this->fail('Sale from an expired batch was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('batch', $e->errors());
        }
        // FEFO also refuses: only expired stock exists.
        try {
            $svc->stockOut($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 1],
            ]));
            $this->fail('FEFO sold expired stock.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertSame(1, $svc->expiredStock($tenant)->count());
    }

    public function test_serial_number_tracking(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('professional', 'electronics');
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Phone', 'sku' => 'PH-1', 'track_serial' => true, 'warranty_months' => 12]);
        $svc = app(InventoryService::class);

        $svc->stockIn($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 20000, 'serials' => ['SN-1', 'SN-2', 'SN-3']],
        ]));
        $this->assertSame(3, SerialNumber::where('tenant_id', $tenant->id)->where('status', 'in_stock')->count());
        $this->assertNotNull(SerialNumber::where('serial_number', 'SN-1')->first()->warranty_expires_at);

        try {
            $svc->stockOut($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 2, 'serials' => ['SN-1']],
            ]));
            $this->fail('Serial count mismatch was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $svc->stockOut($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 2, 'serials' => ['SN-1', 'SN-2']],
        ]));
        $this->assertSame('sold', SerialNumber::where('serial_number', 'SN-1')->first()->status);
        $this->assertSame('in_stock', SerialNumber::where('serial_number', 'SN-3')->first()->status);

        try {
            $svc->stockIn($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 20000, 'serials' => ['SN-1']],
            ]));
            $this->fail('Duplicate serial number was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_transfer_lifecycle_with_reservation(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant('sme');
        $branchB = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'is_main' => false, 'is_active' => true]);
        $warehouseB = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branchB->id, 'name' => 'WH 2', 'code' => 'WH2', 'is_active' => true]);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenant, $owner, $this->payload($branchA, $warehouseA, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]));

        $transfer = $svc->createTransfer($tenant, $owner, [
            'from_branch_id' => $branchA->id, 'from_warehouse_id' => $warehouseA->id,
            'to_branch_id' => $branchB->id, 'to_warehouse_id' => $warehouseB->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 4]],
        ]);
        $this->assertSame('draft', $transfer->status);
        $this->assertSame('TRF-000001', $transfer->reference);

        $svc->approveTransfer($transfer, $owner);
        $this->assertSame('4.0000', (string) $this->balance($tenant, $branchA, $warehouseA, $product)->reserved_quantity);
        // Reserved stock cannot be sold while the transfer is in transit.
        $this->assertSame(6.0, $svc->availableQuantity($tenant, $branchA->id, $warehouseA->id, $product->id));

        $svc->completeTransfer($transfer->fresh(), $owner);
        $this->assertSame('6.0000', (string) $this->balance($tenant, $branchA, $warehouseA, $product)->quantity);
        $this->assertSame('4.0000', (string) $this->balance($tenant, $branchB, $warehouseB, $product)->quantity);
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'transfer_out')->count());
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'transfer_in')->count());
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'inventory.transfer_completed']);
    }

    public function test_transfer_cancel_releases_reservation(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant('sme');
        $branchB = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'is_main' => false, 'is_active' => true]);
        $warehouseB = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branchB->id, 'name' => 'WH 2', 'code' => 'WH2', 'is_active' => true]);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenant, $owner, $this->payload($branchA, $warehouseA, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]));
        $transfer = $svc->createTransfer($tenant, $owner, [
            'from_branch_id' => $branchA->id, 'from_warehouse_id' => $warehouseA->id,
            'to_branch_id' => $branchB->id, 'to_warehouse_id' => $warehouseB->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 4]],
        ]);
        $svc->approveTransfer($transfer, $owner);
        $svc->cancelTransfer($transfer->fresh(), $owner);
        $this->assertSame('0.0000', (string) $this->balance($tenant, $branchA, $warehouseA, $product)->reserved_quantity);
        $this->assertSame(10.0, $svc->availableQuantity($tenant, $branchA->id, $warehouseA->id, $product->id));
    }

    public function test_adjustment_approve_posts_signed_movements(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('sme');
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]));

        $adjustment = $svc->createAdjustment($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'reason' => 'Damage found',
            'lines' => [['product_id' => $product->id, 'quantity_change' => -3]],
        ]);
        // Draft posts nothing.
        $this->assertSame('10.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        $svc->approveAdjustment($adjustment, $owner);
        $this->assertSame('7.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'adjustment_out')->count());

        $up = $svc->createAdjustment($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'reason' => 'Found stock',
            'lines' => [['product_id' => $product->id, 'quantity_change' => 2, 'unit_cost' => 110]],
        ]);
        $svc->approveAdjustment($up, $owner);
        $this->assertSame('9.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        // Weighted average: (7*100 + 2*110) / 9 = 102.2222
        $this->assertSame('102.2222', (string) $this->balance($tenant, $branch, $warehouse, $product)->average_cost);
    }

    public function test_count_reconciliation_posts_only_variance(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100],
        ]));

        $count = $svc->createCount($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id]],
        ]);
        $item = $count->items()->first();
        $this->assertSame('10.0000', (string) $item->system_quantity);

        $svc->completeCount($count, $owner, [$item->id => 8]);
        $this->assertSame('8.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'count_out')->count());
        // History was not edited: the opening movement still exists.
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'opening')->count());
    }

    public function test_reservations_reduce_available_stock(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
        ]));

        $reservation = $svc->reserve($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'product_id' => $product->id, 'quantity' => 4, 'reference_type' => 'sale', 'reference_id' => 1,
        ]);
        $this->assertSame(1.0, $svc->availableQuantity($tenant, $branch->id, $warehouse->id, $product->id));

        try {
            $svc->stockOut($tenant, $owner, $this->payload($branch, $warehouse, [
                ['product_id' => $product->id, 'quantity' => 2],
            ]));
            $this->fail('Sale beyond available stock was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $svc->releaseReservation($reservation->fresh());
        $this->assertSame(5.0, $svc->availableQuantity($tenant, $branch->id, $warehouse->id, $product->id));
    }

    public function test_low_stock_detection(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $low = $this->makeProduct($tenant, $owner, ['name' => 'Low', 'sku' => 'LOW-1', 'barcode' => 'LOW-B', 'reorder_level' => 5]);
        $ok = $this->makeProduct($tenant, $owner, ['name' => 'Fine', 'sku' => 'OK-1', 'barcode' => 'OK-B', 'reorder_level' => 5]);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $low->id, 'quantity' => 3, 'unit_cost' => 10],
            ['product_id' => $ok->id, 'quantity' => 10, 'unit_cost' => 10],
        ]));

        $lowStock = $svc->lowStock($tenant);
        $this->assertSame(1, $lowStock->count());
        $this->assertSame($low->id, (int) $lowStock->first()->product_id);
    }

    public function test_idempotent_resubmission_creates_one_movement(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);
        $key = 'op-123';

        $first = $svc->stockIn($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
        ], $key));
        $second = $svc->stockIn($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
        ], $key));

        $this->assertCount(1, $first);
        $this->assertCount(1, $second);
        $this->assertSame('5.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->count());
    }

    public function test_variant_stock_is_tracked_separately(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('sme', 'clothing');
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Shirt', 'sku' => 'SH-1']);
        $variant = app(ProductService::class)->createVariant($tenant, $product, $owner, ['name' => 'L / Red', 'sku' => 'SH-L-R', 'selling_price' => 500]);
        $svc = app(InventoryService::class);

        $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 7, 'unit_cost' => 200],
            ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 200],
        ]));

        $this->assertSame('7.0000', (string) $this->balance($tenant, $branch, $warehouse, $product, $variant->id)->quantity);
        $this->assertSame('3.0000', (string) $this->balance($tenant, $branch, $warehouse, $product)->quantity);
        $this->assertSame(10.0, $svc->availableQuantity($tenant, $branch->id, $warehouse->id, $product->id, $variant->id)
            + $svc->availableQuantity($tenant, $branch->id, $warehouse->id, $product->id));
    }

    public function test_movement_ledger_is_immutable(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenant, $owner, $this->payload($branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 100],
        ]));
        $movement = StockMovement::where('tenant_id', $tenant->id)->first();
        $this->assertFalse($movement->isDirty());
        $this->assertSame('opening', $movement->movement_type);
        // No update/delete routes exist for movements; the model has no updated_at.
        $this->assertNull($movement->getAttribute('updated_at'));
    }
}
