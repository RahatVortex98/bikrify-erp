<?php

namespace Tests\Feature;

use App\Livewire\Tenant\PurchaseManager;
use App\Livewire\Tenant\SupplierManager;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\TenantEntitlement;
use App\Models\User;
use App\Models\UserBranchAssignment;
use App\Models\Warehouse;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SupplierService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PurchaseSecurityTest extends TestCase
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
            'business_name' => 'Secure Purchase Shop', 'industry_slug' => 'general_retail', 'plan_slug' => $plan,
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

    private function secondBranch(Tenant $tenant): array
    {
        $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch Two', 'is_main' => false]);
        $warehouse = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Warehouse Two']);

        return [$branch, $warehouse];
    }

    private function makeSupplier(Tenant $tenant, User $owner): Supplier
    {
        return app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Acme']);
    }

    private function makeProduct(Tenant $tenant, User $owner): Product
    {
        return app(ProductService::class)->createProduct($tenant, $owner, [
            'name' => 'Widget', 'sku' => 'WDG-1', 'purchase_price' => 100, 'selling_price' => 150,
        ]);
    }

    public function test_cross_tenant_purchase_and_supplier_invisible(): void
    {
        [$tenantA, $ownerA, $branchA, $warehouseA] = $this->setupTenant('sme', 'a@example.test');
        [$tenantB, $ownerB] = $this->setupTenant('sme', 'b@example.test');
        $supplier = $this->makeSupplier($tenantA, $ownerA);
        $product = $this->makeProduct($tenantA, $ownerA);
        $purchase = app(PurchaseService::class)->createPurchase($tenantA, $ownerA, [
            'supplier_id' => $supplier->id, 'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'order_date' => now()->toDateString(),
            'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10]],
        ]);

        // Tenant B cannot resolve, receive, pay or list tenant A's records.
        try {
            app(PurchaseService::class)->resolvePurchase($tenantB, $purchase->id);
            $this->fail('Cross-tenant purchase was resolvable.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
        try {
            app(SupplierService::class)->resolveSupplier($tenantB, $supplier->id);
            $this->fail('Cross-tenant supplier was resolvable.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }

        $this->actingAs($ownerB);
        $this->get(route('app.purchases'))->assertOk()->assertDontSee($purchase->reference);
        $this->get(route('app.suppliers'))->assertOk()->assertDontSee('Acme');
    }

    public function test_same_supplier_code_allowed_across_tenants(): void
    {
        [$tenantA, $ownerA] = $this->setupTenant('sme', 'a@example.test');
        [$tenantB, $ownerB] = $this->setupTenant('sme', 'b@example.test');
        $a = app(SupplierService::class)->createSupplier($tenantA, $ownerA, ['name' => 'A', 'code' => 'SUP-1']);
        $b = app(SupplierService::class)->createSupplier($tenantB, $ownerB, ['name' => 'B', 'code' => 'SUP-1']);
        $this->assertSame('SUP-1', $a->code);
        $this->assertSame('SUP-1', $b->code);
    }

    public function test_staff_cannot_create_po_in_unassigned_branch(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant();
        [$branchB, $warehouseB] = $this->secondBranch($tenant);
        $staff = $this->makeStaff($tenant, 'staff@example.test', $branchA);
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);

        try {
            app(PurchaseService::class)->createPurchase($tenant, $staff, [
                'supplier_id' => $supplier->id, 'branch_id' => $branchB->id, 'warehouse_id' => $warehouseB->id,
                'order_date' => now()->toDateString(),
                'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10]],
            ]);
            $this->fail('Staff created a PO in an unassigned branch.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Same staff CAN create in the assigned branch.
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $staff, [
            'supplier_id' => $supplier->id, 'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'order_date' => now()->toDateString(),
            'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10]],
        ]);
        $this->assertSame($branchA->id, $purchase->branch_id);
    }

    public function test_staff_cannot_receive_po_in_unassigned_branch(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant();
        [$branchB, $warehouseB] = $this->secondBranch($tenant);
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);
        $purchaseB = $svc->createPurchase($tenant, $owner, [
            'supplier_id' => $supplier->id, 'branch_id' => $branchB->id, 'warehouse_id' => $warehouseB->id,
            'order_date' => now()->toDateString(),
            'lines' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 10]],
        ]);
        $svc->orderPurchase($purchaseB, $owner);
        $staff = $this->makeStaff($tenant, 'staff@example.test', $branchA);
        $item = $purchaseB->items()->first();

        try {
            $svc->receivePurchase($purchaseB->fresh(), $staff, ['lines' => [
                ['purchase_item_id' => $item->id, 'quantity' => 1, 'unit_cost' => 10],
            ]]);
            $this->fail('Staff received goods in an unassigned branch.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        $this->assertSame(0, StockMovement::where('tenant_id', $tenant->id)->count());
    }

    public function test_purchases_query_scoped_to_assigned_branches(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant();
        [$branchB, $warehouseB] = $this->secondBranch($tenant);
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(PurchaseService::class);
        $svc->createPurchase($tenant, $owner, [
            'supplier_id' => $supplier->id, 'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'order_date' => now()->toDateString(),
            'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10]],
        ]);
        $hidden = $svc->createPurchase($tenant, $owner, [
            'supplier_id' => $supplier->id, 'branch_id' => $branchB->id, 'warehouse_id' => $warehouseB->id,
            'order_date' => now()->toDateString(), 'reference' => 'PO-HIDDEN',
            'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10]],
        ]);
        $staff = $this->makeStaff($tenant, 'staff@example.test', $branchA);

        $ids = $svc->purchasesQuery($tenant, $staff)->pluck('id')->all();
        $this->assertNotContains($hidden->id, $ids);
        $this->assertCount(1, $ids);
    }

    public function test_disabled_purchases_module_blocks_service(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        TenantEntitlement::where('tenant_id', $tenant->id)->where('module_key', 'purchases')->update(['enabled' => false]);
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);

        try {
            app(PurchaseService::class)->createPurchase($tenant, $owner, [
                'supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
                'order_date' => now()->toDateString(),
                'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 10]],
            ]);
            $this->fail('PO created with the purchases module disabled.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->actingAs($owner);
        $this->get(route('app.purchases'))->assertForbidden();
    }

    public function test_guests_redirected_from_purchase_pages(): void
    {
        $this->get(route('app.purchases'))->assertRedirect('/login');
        $this->get(route('app.suppliers'))->assertRedirect('/login');
    }

    public function test_livewire_purchase_page_creates_order(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $this->actingAs($owner);

        Livewire::test(PurchaseManager::class)
            ->set('supplier_id', $supplier->id)
            ->set('branch_id', $branch->id)
            ->set('warehouse_id', $warehouse->id)
            ->set('order_date', now()->toDateString())
            ->set('lines.0.product_id', $product->id)
            ->set('lines.0.quantity', '3')
            ->set('lines.0.unit_cost', '100')
            ->call('savePurchase')
            ->assertHasNoErrors();

        $purchase = Purchase::where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($purchase);
        $this->assertSame('300.00', (string) $purchase->grand_total);
        $this->assertSame(Purchase::DRAFT, $purchase->status);
    }

    public function test_livewire_branch_enforced_on_purchase_page(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant();
        [$branchB, $warehouseB] = $this->secondBranch($tenant);
        $supplier = $this->makeSupplier($tenant, $owner);
        $product = $this->makeProduct($tenant, $owner);
        $staff = $this->makeStaff($tenant, 'staff@example.test', $branchA);
        $this->actingAs($staff);

        Livewire::test(PurchaseManager::class)
            ->set('supplier_id', $supplier->id)
            ->set('branch_id', $branchB->id)
            ->set('warehouse_id', $warehouseB->id)
            ->set('order_date', now()->toDateString())
            ->set('lines.0.product_id', $product->id)
            ->set('lines.0.quantity', '1')
            ->set('lines.0.unit_cost', '10')
            ->call('savePurchase')
            ->assertHasErrors(['branch_id']);

        $this->assertSame(0, Purchase::where('tenant_id', $tenant->id)->count());
    }

    public function test_livewire_supplier_page_creates_supplier(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->actingAs($owner);

        Livewire::test(SupplierManager::class)
            ->set('name', 'Live Supplier')
            ->set('phone', '01800000000')
            ->set('credit_limit', '5000')
            ->set('payment_terms_days', '30')
            ->set('opening_balance', '0')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(Supplier::where('tenant_id', $tenant->id)->where('name', 'Live Supplier')->exists());
    }
}
