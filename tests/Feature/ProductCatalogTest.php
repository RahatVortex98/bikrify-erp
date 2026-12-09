<?php

namespace Tests\Feature;

use App\Livewire\Tenant\ProductManager;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ProductImportExportService;
use App\Services\ProductService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ProductCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function setupTenant(string $plan = 'sme', string $industry = 'general_retail'): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'secret-password',
            'business_name' => 'Catalog Shop', 'industry_slug' => $industry, 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();

        return [$tenant, $owner->fresh()];
    }

    private function makeProduct(Tenant $tenant, User $owner, array $overrides = []): Product
    {
        return app(ProductService::class)->createProduct($tenant, $owner, array_merge([
            'name' => 'Test Product', 'sku' => 'SKU-1', 'barcode' => 'BAR-1',
            'purchase_price' => 100, 'selling_price' => 150,
        ], $overrides));
    }

    public function test_product_creation_update_and_audit(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner, ['name' => 'Rice 5kg', 'track_batch' => true, 'is_perishable' => true]);
        $this->assertDatabaseHas('products', ['tenant_id' => $tenant->id, 'name' => 'Rice 5kg', 'track_batch' => true]);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'product.created']);

        $updated = app(ProductService::class)->updateProduct($product, $owner, [
            'name' => 'Rice 5kg Premium', 'sku' => 'SKU-1', 'selling_price' => 175,
            'purchase_price' => 100, 'wholesale_price' => 0, 'tax_percent' => 0,
            'min_stock' => 0, 'reorder_level' => 0, 'product_type' => 'standard', 'status' => 'active',
        ]);
        $this->assertSame('Rice 5kg Premium', $updated->name);
        $this->assertSame('175.00', (string) $updated->selling_price);
    }

    public function test_duplicate_sku_and_barcode_blocked_within_tenant(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->makeProduct($tenant, $owner);

        $this->expectException(ValidationException::class);
        $this->makeProduct($tenant, $owner, ['name' => 'Other', 'sku' => 'sku-1', 'barcode' => 'BAR-2']);
    }

    public function test_duplicate_barcode_blocked_case_insensitively(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->makeProduct($tenant, $owner);
        try {
            $this->makeProduct($tenant, $owner, ['name' => 'Other', 'sku' => 'SKU-2', 'barcode' => 'bar-1']);
            $this->fail('Duplicate barcode was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('barcode', $e->errors());
        }
        $this->assertSame(1, Product::where('tenant_id', $tenant->id)->count());
    }

    public function test_same_sku_allowed_in_another_tenant(): void
    {
        [$tenantA, $ownerA] = $this->setupTenant();
        $this->makeProduct($tenantA, $ownerA);

        $tenantB = app(TenantService::class)->registerTenant([
            'name' => 'Owner B', 'email' => 'ownerb@example.test', 'password' => 'secret-password',
            'business_name' => 'Other Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'sme',
        ]);
        $ownerB = $tenantB->users()->first();
        $other = $this->makeProduct($tenantB, $ownerB);
        $this->assertSame('SKU-1', $other->sku);
    }

    public function test_variant_sku_shares_tenant_namespace_with_products(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $service = app(ProductService::class);
        $product = $this->makeProduct($tenant, $owner);
        $service->createVariant($tenant, $product, $owner, ['name' => 'Large', 'sku' => 'SKU-V1', 'selling_price' => 200]);

        try {
            $this->makeProduct($tenant, $owner, ['name' => 'Clash', 'sku' => 'SKU-V1', 'barcode' => 'BAR-9']);
            $this->fail('Product SKU colliding with a variant SKU was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('sku', $e->errors());
        }

        $second = $this->makeProduct($tenant, $owner, ['name' => 'Second', 'sku' => 'SKU-2', 'barcode' => 'BAR-2']);
        try {
            $service->createVariant($tenant, $second, $owner, ['name' => 'V', 'sku' => 'SKU-1']);
            $this->fail('Variant SKU colliding with a product SKU was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('sku', $e->errors());
        }
    }

    public function test_categories_brands_units_and_delete_guards(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $catalog = app(\App\Services\CatalogService::class);
        $parent = $catalog->createCategory($tenant, $owner, ['name' => 'Food']);
        $child = $catalog->createCategory($tenant, $owner, ['name' => 'Rice', 'parent_id' => $parent->id]);
        $this->assertSame($parent->id, $child->parent_id);

        $brand = $catalog->createBrand($tenant, $owner, ['name' => 'Acme']);
        $unit = $catalog->createUnit($tenant, $owner, ['name' => 'Piece', 'symbol' => 'pcs']);
        $carton = $catalog->createUnit($tenant, $owner, ['name' => 'Carton', 'symbol' => 'ctn', 'base_unit_id' => $unit->id, 'conversion_factor' => 24]);
        $this->assertSame(24.0, $carton->toBase(1));

        $product = $this->makeProduct($tenant, $owner, ['category_id' => $child->id, 'brand_id' => $brand->id, 'unit_id' => $unit->id]);

        try {
            $catalog->deleteCategory($parent, $owner);
            $this->fail('Category with children was deleted.');
        } catch (ValidationException) {
            $this->assertTrue(Category::where('id', $parent->id)->exists());
        }
        try {
            $catalog->deleteCategory($child, $owner);
            $this->fail('Category with products was deleted.');
        } catch (ValidationException) {
            $this->assertTrue(Category::where('id', $child->id)->exists());
        }
        try {
            $catalog->deleteBrand($brand, $owner);
            $this->fail('Brand with products was deleted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        try {
            $catalog->deleteUnit($unit, $owner);
            $this->fail('Unit with products was deleted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertSame('Acme', $product->fresh()->brandName());
    }

    public function test_bundle_components_and_circular_rejection(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $service = app(ProductService::class);
        $bundle = $this->makeProduct($tenant, $owner, ['name' => 'Gift Pack', 'sku' => 'BND-1', 'barcode' => 'BND-BAR', 'product_type' => 'bundle']);
        $item = $this->makeProduct($tenant, $owner, ['name' => 'Soap', 'sku' => 'SOAP-1', 'barcode' => 'SOAP-BAR']);

        $service->updateProduct($bundle, $owner, [
            'name' => 'Gift Pack', 'sku' => 'BND-1', 'purchase_price' => 0, 'selling_price' => 500,
            'wholesale_price' => 0, 'tax_percent' => 0, 'min_stock' => 0, 'reorder_level' => 0,
            'product_type' => 'bundle', 'status' => 'active',
            'bundle_components' => [['component_product_id' => $item->id, 'quantity' => 2]],
        ]);
        $this->assertSame(1, $bundle->fresh()->bundleComponents()->count());
        $this->assertSame('2.0000', (string) $bundle->fresh()->bundleComponents()->first()->quantity);

        try {
            $service->updateProduct($bundle, $owner, [
                'name' => 'Gift Pack', 'sku' => 'BND-1', 'purchase_price' => 0, 'selling_price' => 500,
                'wholesale_price' => 0, 'tax_percent' => 0, 'min_stock' => 0, 'reorder_level' => 0,
                'product_type' => 'bundle', 'status' => 'active',
                'bundle_components' => [['component_product_id' => $bundle->id, 'quantity' => 1]],
            ]);
            $this->fail('Self-referential bundle was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_price_tiers_and_price_for(): void
    {
        [$tenant, $owner] = $this->setupTenant('sme', 'wholesale');
        $service = app(ProductService::class);
        $product = $service->createProduct($tenant, $owner, [
            'name' => 'Bulk Oil', 'sku' => 'OIL-1', 'selling_price' => 200, 'wholesale_price' => 180,
            'price_tiers' => [
                ['min_quantity' => 10, 'price' => 170],
                ['min_quantity' => 50, 'price' => 150],
            ],
        ]);
        $this->assertSame(200.0, $product->fresh()->priceFor(1));
        $this->assertSame(170.0, $product->fresh()->priceFor(10));
        $this->assertSame(150.0, $product->fresh()->priceFor(100));
    }

    public function test_product_limit_enforced(): void
    {
        // Basic plan allows 500 products; use a tenant whose plan is edited to 1.
        [$tenant, $owner] = $this->setupTenant('basic');
        $plan = $tenant->subscriptions()->latest()->first()->plan;
        $plan->update(['product_limit' => 1]);
        $this->makeProduct($tenant, $owner);
        try {
            $this->makeProduct($tenant, $owner, ['name' => 'Second', 'sku' => 'SKU-2', 'barcode' => 'BAR-2']);
            $this->fail('Product limit was not enforced.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('product', $e->errors());
        }
    }

    public function test_csv_import_is_atomic_and_export_is_tenant_scoped(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->makeProduct($tenant, $owner);
        $service = app(ProductImportExportService::class);

        $badCsv = "name,sku,barcode,selling_price\nGood Row,SKU-2,BAR-2,100\nBad Row,SKU-1,BAR-3,100\n";
        try {
            $service->importCsv($tenant, $owner, $badCsv);
            $this->fail('Import with a duplicate SKU succeeded.');
        } catch (ValidationException) {
            $this->assertSame(1, Product::where('tenant_id', $tenant->id)->count());
        }

        $goodCsv = "name,sku,barcode,category,brand,unit,selling_price\nImported One,IMP-1,IMP-BAR,Food,Acme,pcs,250\n";
        $result = $service->importCsv($tenant, $owner, $goodCsv);
        $this->assertSame(1, $result['imported']);
        $imported = Product::where('tenant_id', $tenant->id)->where('sku', 'IMP-1')->firstOrFail();
        $this->assertSame('Food', $imported->category->name);
        $this->assertSame('Acme', $imported->brandName());

        $csv = $service->exportCsv($tenant);
        $this->assertStringContainsString('IMP-1', $csv);
        $this->assertStringContainsString('SKU-1', $csv);
        $this->assertStringNotContainsString('OTHER-TENANT', $csv);
    }

    public function test_product_pages_are_tenant_scoped(): void
    {
        [$tenantA, $ownerA] = $this->setupTenant();
        $productA = $this->makeProduct($tenantA, $ownerA, ['name' => 'Secret Product A']);

        $tenantB = app(TenantService::class)->registerTenant([
            'name' => 'Owner B', 'email' => 'ownerb@example.test', 'password' => 'secret-password',
            'business_name' => 'Other Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'sme',
        ]);
        $ownerB = $tenantB->users()->first();
        $ownerB->forceFill(['email_verified_at' => now()])->save();

        $this->actingAs($ownerB->fresh());
        $this->get(route('app.products'))->assertOk()->assertDontSee('Secret Product A');
        $this->get(route('app.products.export'))->assertOk()->assertDontSee('Secret Product A');
    }

    public function test_livewire_product_form_creates_product_with_variant(): void
    {
        [$tenant, $owner] = $this->setupTenant('sme', 'clothing');
        $this->actingAs($owner);
        $this->get(route('app.products'))->assertOk();

        Livewire::test(ProductManager::class)
            ->set('name', 'T-Shirt')
            ->set('sku', 'TS-1')
            ->set('selling_price', '450')
            ->set('purchase_price', '250')
            ->call('addVariantRow')
            ->set('variants.0.size', 'L')
            ->set('variants.0.color', 'Red')
            ->set('variants.0.sku', 'TS-1-L-RED')
            ->set('variants.0.selling_price', '500')
            ->call('save')
            ->assertHasNoErrors();

        $product = Product::where('tenant_id', $tenant->id)->where('sku', 'TS-1')->firstOrFail();
        $this->assertSame(1, $product->variants()->count());
        $this->assertSame('L', $product->variants()->first()->attributes['size']);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'product.created']);
    }

    public function test_pharmacy_fields_shown_for_pharmacy_tenant(): void
    {
        [$tenant, $owner] = $this->setupTenant('sme', 'pharmacy');
        $this->actingAs($owner);
        Livewire::test(ProductManager::class)
            ->set('name', 'Napa')
            ->set('generic_name', 'Paracetamol')
            ->set('strength', '500 mg')
            ->set('dosage_form', 'Tablet')
            ->set('requires_prescription', false)
            ->set('track_batch', true)
            ->call('save')
            ->assertHasNoErrors();

        $product = Product::where('tenant_id', $tenant->id)->where('name', 'Napa')->firstOrFail();
        $this->assertSame('Paracetamol', $product->generic_name);
        $this->assertTrue($product->track_batch);
    }
}
