<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\Tenant;
use App\Models\TenantEntitlement;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\UserBranchAssignment;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\SaleService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SalesSecurityTest extends TestCase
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

    private function makeStaff(Tenant $tenant, Branch $branch, string $email): User
    {
        $staff = User::create([
            'tenant_id' => $tenant->id, 'name' => 'Cashier', 'email' => $email,
            'password' => bcrypt('secret-password'), 'role' => 'staff', 'status' => 'active',
        ]);
        $staff->forceFill(['email_verified_at' => now()])->save();
        UserBranchAssignment::create(['tenant_id' => $tenant->id, 'user_id' => $staff->id, 'branch_id' => $branch->id]);

        return $staff->fresh();
    }

    private function makeProduct(Tenant $tenant, User $owner, array $overrides = []): Product
    {
        return app(ProductService::class)->createProduct($tenant, $owner, array_merge([
            'name' => 'Widget', 'sku' => 'WDG-1', 'purchase_price' => 100, 'selling_price' => 150,
        ], $overrides));
    }

    private function stock(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, Product $product, float $qty): void
    {
        app(InventoryService::class)->openingStock($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => $qty, 'unit_cost' => 100]],
        ]);
    }

    private function balanceQty(Tenant $tenant, Branch $branch, Warehouse $warehouse, Product $product): float
    {
        $balance = StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->where('variant_id', 0)->where('batch_id', 0)->first();

        return $balance ? (float) $balance->quantity : 0.0;
    }

    private function disableFeature(Tenant $tenant, string $feature): void
    {
        TenantEntitlement::where('tenant_id', $tenant->id)->where('feature_key', $feature)->update(['enabled' => false]);
    }

    // ------------------------------------------------------------------
    // Tenant isolation
    // ------------------------------------------------------------------

    public function test_cross_tenant_sale_and_product_access_blocked(): void
    {
        [$tenantA, $ownerA, $branchA, $warehouseA] = $this->setupTenant('sme', 'a@example.test');
        [$tenantB, $ownerB] = $this->setupTenant('sme', 'b@example.test');
        $productA = $this->makeProduct($tenantA, $ownerA);
        $this->stock($tenantA, $ownerA, $branchA, $warehouseA, $productA, 5);

        $svc = app(SaleService::class);
        // Tenant B's cashier cannot sell tenant A's product.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $svc->checkout($tenantB, $ownerB, [
            'branch_id' => $tenantB->branches()->first()->id,
            'warehouse_id' => $tenantB->branches()->first()->warehouses()->first()->id,
            'lines' => [['product_id' => $productA->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);
    }

    public function test_tenant_b_cannot_resolve_tenant_a_sale(): void
    {
        [$tenantA, $ownerA, $branchA, $warehouseA] = $this->setupTenant('sme', 'a@example.test');
        [$tenantB, $ownerB] = $this->setupTenant('sme', 'b@example.test');
        $product = $this->makeProduct($tenantA, $ownerA);
        $this->stock($tenantA, $ownerA, $branchA, $warehouseA, $product, 5);
        $sale = app(SaleService::class)->checkout($tenantA, $ownerA, [
            'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(SaleService::class)->resolveSale($tenantB, $sale->id);
    }

    public function test_sales_query_never_leaks_other_tenant_rows(): void
    {
        [$tenantA, $ownerA, $branchA, $warehouseA] = $this->setupTenant('sme', 'a@example.test');
        [$tenantB, $ownerB] = $this->setupTenant('sme', 'b@example.test');
        $product = $this->makeProduct($tenantA, $ownerA);
        $this->stock($tenantA, $ownerA, $branchA, $warehouseA, $product, 5);
        app(SaleService::class)->checkout($tenantA, $ownerA, [
            'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);

        $rows = app(SaleService::class)->salesQuery($tenantB, $ownerB, [])->get();
        $this->assertCount(0, $rows);
    }

    // ------------------------------------------------------------------
    // Branch authorization
    // ------------------------------------------------------------------

    public function test_staff_cannot_checkout_at_unassigned_branch(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant();
        $branchB = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch B', 'code' => 'B2', 'is_main' => false]);
        $warehouseB = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branchB->id, 'name' => 'WH B', 'code' => 'WHB2']);
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branchB, $warehouseB, $product, 5);
        $staff = $this->makeStaff($tenant, $branchA, 'cashier@example.test');

        $this->expectException(AuthorizationException::class);
        app(SaleService::class)->checkout($tenant, $staff, [
            'branch_id' => $branchB->id, 'warehouse_id' => $warehouseB->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);
    }

    public function test_staff_sales_list_scoped_to_assigned_branches(): void
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant();
        $branchB = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch B', 'code' => 'B2', 'is_main' => false]);
        $warehouseB = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branchB->id, 'name' => 'WH B', 'code' => 'WHB2']);
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branchA, $warehouseA, $product, 5);
        $this->stock($tenant, $owner, $branchB, $warehouseB, $product, 5);
        $svc = app(SaleService::class);
        $svc->checkout($tenant, $owner, [
            'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);
        $svc->checkout($tenant, $owner, [
            'branch_id' => $branchB->id, 'warehouse_id' => $warehouseB->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);
        $staff = $this->makeStaff($tenant, $branchA, 'cashier@example.test');

        $rows = $svc->salesQuery($tenant, $staff, [])->get();
        $this->assertCount(1, $rows);
        $this->assertSame($branchA->id, (int) $rows->first()->branch_id);
    }

    // ------------------------------------------------------------------
    // Entitlements
    // ------------------------------------------------------------------

    public function test_discount_feature_disabled_blocks_discounted_checkout(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('basic');
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, $product, 5);
        // Basic includes pos.discount; disable it to simulate a lower entitlement.
        $this->disableFeature($tenant, 'pos.discount');

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1, 'discount_amount' => 10]],
            'payments' => [['payment_method' => 'cash', 'amount' => 140]],
        ]);
    }

    public function test_partial_payment_feature_disabled_requires_full_payment(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('basic');
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, $product, 5);
        // Basic has no pos.partial_payment entitlement.

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 50]],
            'customer_id' => null,
        ]);
    }

    public function test_returns_feature_disabled_blocks_returns(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('basic');
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, $product, 5);
        $sale = app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->returnSale($sale, $owner, [
            'lines' => [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1, 'restock' => true]],
            'reason' => 'Return', 'refund_method' => 'cash',
        ]);
    }

    public function test_completed_sale_cannot_be_edited_through_draft_update(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, $product, 5);
        $sale = app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->updateDraftSale($sale, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 5]],
        ]);
    }

    // ------------------------------------------------------------------
    // Negative stock setting
    // ------------------------------------------------------------------

    private function enableNegativeStock(Tenant $tenant, User $owner): void
    {
        app(SaleService::class)->setSetting($tenant, $owner, 'pos.allow_negative_stock', '1');
    }

    public function test_negative_stock_setting_defaults_disabled_and_change_is_audited(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->assertFalse(app(SaleService::class)->allowsNegativeStock($tenant));
        $this->enableNegativeStock($tenant, $owner);
        $this->assertTrue(app(SaleService::class)->allowsNegativeStock($tenant));
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'pos.setting_changed')->exists());
        $setting = TenantSetting::where('tenant_id', $tenant->id)->where('key', 'pos.allow_negative_stock')->first();
        $this->assertSame('1', $setting->value);
    }

    public function test_negative_stock_enabled_allows_oversell_with_transparent_history(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, $product, 2);
        $this->enableNegativeStock($tenant, $owner);

        $sale = app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 5]],
            'payments' => [['payment_method' => 'cash', 'amount' => 750]],
        ]);

        $this->assertSame(Sale::COMPLETED, $sale->status);
        $this->assertSame(-3.0, $this->balanceQty($tenant, $branch, $warehouse, $product));
        $movement = \App\Models\StockMovement::where('tenant_id', $tenant->id)
            ->where('movement_type', \App\Models\StockMovement::SALE_OUT)->first();
        $this->assertSame('-3.0000', (string) $movement->balance_after);
    }

    public function test_negative_stock_enabled_still_blocks_batch_tracked_oversell(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['track_batch' => true]);
        app(InventoryService::class)->openingStock($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 100, 'batch_number' => 'B-1', 'expiry_date' => now()->addYear()->toDateString()]],
        ]);
        $this->enableNegativeStock($tenant, $owner);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 5]],
            'payments' => [['payment_method' => 'cash', 'amount' => 750]],
        ]);
    }

    public function test_negative_stock_enabled_still_blocks_serial_oversell(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['track_serial' => true]);
        app(InventoryService::class)->openingStock($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 100, 'serials' => ['SN-1']]],
        ]);
        $this->enableNegativeStock($tenant, $owner);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 2, 'serials' => ['SN-1', 'SN-2']]],
            'payments' => [['payment_method' => 'cash', 'amount' => 300]],
        ]);
    }

    public function test_prescription_rule_blocks_checkout_without_reference_when_configured(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('professional');
        $product = $this->makeProduct($tenant, $owner, ['requires_prescription' => true, 'generic_name' => 'Paracetamol', 'strength' => '500mg']);
        $this->stock($tenant, $owner, $branch, $warehouse, $product, 5);
        app(SaleService::class)->setSetting($tenant, $owner, 'pos.require_prescription_record', '1');

        $this->expectException(ValidationException::class);
        app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);

        $sale = app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 1, 'prescription_ref' => 'RX-2026-001']],
            'payments' => [['payment_method' => 'cash', 'amount' => 150]],
        ]);
        $this->assertSame('RX-2026-001', $sale->items->first()->prescription_ref);
    }
}
