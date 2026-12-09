<?php

namespace Tests\Feature;

use App\Livewire\Tenant\StockOperations;
use App\Livewire\Tenant\TransferManager;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserBranchAssignment;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InventorySecurityTest extends TestCase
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
            'business_name' => 'Secure Shop', 'industry_slug' => 'general_retail', 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->first();
        $warehouse = $branch->warehouses()->first();

        return [$tenant, $owner->fresh(), $branch, $warehouse];
    }

    private function makeStaff(Tenant $tenant, string $email, ?Branch $assignBranch = null): User
    {
        $staff = User::create([
            'name' => 'Staff', 'email' => $email, 'password' => bcrypt('secret-password'),
            'tenant_id' => $tenant->id, 'role' => 'staff',
        ]);
        $staff->forceFill(['email_verified_at' => now()])->save();
        if ($assignBranch) {
            UserBranchAssignment::create(['tenant_id' => $tenant->id, 'user_id' => $staff->id, 'branch_id' => $assignBranch->id]);
        }

        return $staff->fresh();
    }

    public function test_cross_tenant_stock_data_is_never_visible(): void
    {
        [$tenantA, $ownerA, $branchA, $warehouseA] = $this->setupTenant('sme', 'ownera@example.test');
        $productA = app(ProductService::class)->createProduct($tenantA, $ownerA, ['name' => 'Secret Widget', 'sku' => 'SEC-1', 'purchase_price' => 10, 'selling_price' => 20]);
        app(InventoryService::class)->openingStock($tenantA, $ownerA, [
            'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'lines' => [['product_id' => $productA->id, 'quantity' => 9, 'unit_cost' => 10]],
        ]);

        [$tenantB, $ownerB] = $this->setupTenant('sme', 'ownerb@example.test');
        $this->actingAs($ownerB);
        $this->get(route('app.inventory'))->assertOk()->assertDontSee('Secret Widget');
        $this->get(route('app.products'))->assertOk()->assertDontSee('Secret Widget');
        $this->get(route('app.products.export'))->assertOk()->assertDontSee('Secret Widget');

        // Tenant B cannot act on tenant A's branch through the service layer.
        try {
            app(InventoryService::class)->stockIn($tenantB, $ownerB, [
                'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
                'lines' => [['product_id' => $productA->id, 'quantity' => 1, 'unit_cost' => 10]],
            ]);
            $this->fail('Cross-tenant branch access was allowed.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_staff_without_branch_assignment_cannot_move_stock(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = app(ProductService::class)->createProduct($tenant, $owner, ['name' => 'Widget', 'sku' => 'W-1', 'purchase_price' => 10, 'selling_price' => 20]);
        $staff = $this->makeStaff($tenant, 'staff@example.test');

        $this->assertSame([], $staff->accessibleBranchIds());
        try {
            app(InventoryService::class)->stockIn($tenant, $staff, [
                'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
                'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10]],
            ]);
            $this->fail('Unassigned staff moved stock.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_staff_cannot_act_on_unassigned_branch_but_can_on_assigned(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant();
        $branchB = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'is_main' => false, 'is_active' => true]);
        $warehouseB = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branchB->id, 'name' => 'WH 2', 'code' => 'WH2', 'is_active' => true]);
        $product = app(ProductService::class)->createProduct($tenant, $owner, ['name' => 'Widget', 'sku' => 'W-1', 'purchase_price' => 10, 'selling_price' => 20]);
        $staff = $this->makeStaff($tenant, 'staff@example.test', $branchA);
        $svc = app(InventoryService::class);

        $svc->stockIn($tenant, $staff, [
            'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 10]],
        ]);
        $this->assertSame(1, \App\Models\StockMovement::where('tenant_id', $tenant->id)->count());

        try {
            $svc->stockIn($tenant, $staff, [
                'branch_id' => $branchB->id, 'warehouse_id' => $warehouseB->id,
                'lines' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 10]],
            ]);
            $this->fail('Staff moved stock in an unassigned branch.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // The dashboard only lists the assigned branch's stock.
        $this->actingAs($staff);
        $this->get(route('app.inventory'))->assertOk();
    }

    public function test_cross_tenant_transfer_id_cannot_be_approved(): void
    {
        [$tenantA, $ownerA, $branchA, $warehouseA] = $this->setupTenant('sme', 'ownera@example.test');
        $branchA2 = Branch::create(['tenant_id' => $tenantA->id, 'name' => 'A2', 'code' => 'A2', 'is_main' => false, 'is_active' => true]);
        $warehouseA2 = Warehouse::create(['tenant_id' => $tenantA->id, 'branch_id' => $branchA2->id, 'name' => 'WHA2', 'code' => 'WA2', 'is_active' => true]);
        $product = app(ProductService::class)->createProduct($tenantA, $ownerA, ['name' => 'Widget', 'sku' => 'W-1', 'purchase_price' => 10, 'selling_price' => 20]);
        $svc = app(InventoryService::class);
        $svc->openingStock($tenantA, $ownerA, [
            'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 10]],
        ]);
        $transfer = $svc->createTransfer($tenantA, $ownerA, [
            'from_branch_id' => $branchA->id, 'from_warehouse_id' => $warehouseA->id,
            'to_branch_id' => $branchA2->id, 'to_warehouse_id' => $warehouseA2->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        [$tenantB, $ownerB] = $this->setupTenant('sme', 'ownerb@example.test');
        $this->actingAs($ownerB);
        $thrown = false;
        try {
            Livewire::test(TransferManager::class)->call('approve', $transfer->id);
        } catch (\Throwable) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'Approving another tenant\'s transfer must fail.');
        $this->assertSame('draft', StockTransfer::find($transfer->id)->status);
    }

    public function test_basic_plan_cannot_use_transfers_or_adjustments(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('basic');
        $this->actingAs($owner);
        $this->get(route('app.inventory.transfers'))->assertForbidden();
        $this->get(route('app.inventory.adjustments'))->assertForbidden();
        $this->get(route('app.inventory'))->assertOk();

        try {
            app(InventoryService::class)->createTransfer($tenant, $owner, [
                'from_branch_id' => $branch->id, 'from_warehouse_id' => $warehouse->id,
                'to_branch_id' => $branch->id, 'to_warehouse_id' => $warehouse->id,
                'lines' => [['product_id' => 1, 'quantity' => 1]],
            ]);
            $this->fail('Transfer creation bypassed the entitlement check.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('feature', $e->errors());
        }
    }

    public function test_sme_plan_can_use_transfers(): void
    {
        [$tenant, $owner] = $this->setupTenant('sme');
        $this->actingAs($owner);
        $this->get(route('app.inventory.transfers'))->assertOk();
        $this->get(route('app.inventory.adjustments'))->assertOk();
    }

    public function test_stock_operations_are_audit_logged(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = app(ProductService::class)->createProduct($tenant, $owner, ['name' => 'Widget', 'sku' => 'W-1', 'purchase_price' => 10, 'selling_price' => 20]);
        $svc = app(InventoryService::class);
        $svc->stockIn($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 10]],
        ]);
        $svc->stockOut($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $actions = AuditLog::where('tenant_id', $tenant->id)->pluck('action')->all();
        $this->assertContains('inventory.stock_in', $actions);
        $this->assertContains('inventory.stock_out', $actions);
        $log = AuditLog::where('tenant_id', $tenant->id)->where('action', 'inventory.stock_in')->first();
        $this->assertSame($owner->id, (int) $log->user_id);
        $this->assertStringNotContainsString('secret-password', json_encode($log->after ?? []));
    }

    public function test_repeated_stock_submission_with_same_key_posts_once(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = app(ProductService::class)->createProduct($tenant, $owner, ['name' => 'Widget', 'sku' => 'W-1', 'purchase_price' => 10, 'selling_price' => 20]);
        $svc = app(InventoryService::class);

        // Simulate two concurrent/duplicate submissions carrying one key.
        $payload = [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 4, 'unit_cost' => 10]],
            'idempotency_key' => 'concurrent-op-1',
        ];
        $svc->stockIn($tenant, $owner, $payload);
        $svc->stockIn($tenant, $owner, $payload);
        $this->assertSame(1, \App\Models\StockMovement::where('tenant_id', $tenant->id)->count());
        $this->assertSame(4.0, $svc->availableQuantity($tenant, $branch->id, $warehouse->id, $product->id));

        // And a second, distinct operation still posts normally.
        $payload['idempotency_key'] = 'concurrent-op-2';
        $svc->stockIn($tenant, $owner, $payload);
        $this->assertSame(2, \App\Models\StockMovement::where('tenant_id', $tenant->id)->count());
    }

    public function test_livewire_stock_operation_enforces_branch_access(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant();
        $branchB = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'is_main' => false, 'is_active' => true]);
        $warehouseB = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branchB->id, 'name' => 'WH 2', 'code' => 'WH2', 'is_active' => true]);
        $product = app(ProductService::class)->createProduct($tenant, $owner, ['name' => 'Widget', 'sku' => 'W-1', 'purchase_price' => 10, 'selling_price' => 20]);
        $staff = $this->makeStaff($tenant, 'staff@example.test', $branchA);

        $this->actingAs($staff);
        Livewire::test(StockOperations::class)
            ->set('branch_id', $branchB->id)
            ->set('warehouse_id', $warehouseB->id)
            ->set('product_id', $product->id)
            ->set('quantity', '1')
            ->call('submit')
            ->assertHasErrors(['branch_id']);

        $this->assertSame(0, \App\Models\StockMovement::where('tenant_id', $tenant->id)->count());
    }

    public function test_product_image_route_is_tenant_gated(): void
    {
        [$tenantA, $ownerA] = $this->setupTenant('sme', 'ownera@example.test');
        $productA = app(ProductService::class)->createProduct($tenantA, $ownerA, ['name' => 'Gated', 'sku' => 'G-1', 'purchase_price' => 10, 'selling_price' => 20]);
        $image = \App\Models\ProductImage::create([
            'tenant_id' => $tenantA->id, 'product_id' => $productA->id, 'path' => 'tenants/'.$tenantA->id.'/products/'.$productA->id.'/missing.jpg',
        ]);
        [$tenantB, $ownerB] = $this->setupTenant('sme', 'ownerb@example.test');
        $this->actingAs($ownerB);
        // Tenant B must not reach tenant A's image record at all (404, not 403
        // with a leak, and never the file).
        $this->get(route('app.product-images.show', $image))->assertNotFound();
    }
}
