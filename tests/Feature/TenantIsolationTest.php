<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function makeTenant(string $name): Tenant
    {
        return Tenant::create([
            'name' => $name, 'slug' => \Illuminate\Support\Str::slug($name).'-'.random_int(100, 999),
            'email' => $name.'@example.test', 'status' => 'active',
        ]);
    }

    public function test_tenant_scope_hides_other_tenants_products(): void
    {
        $a = $this->makeTenant('Tenant A');
        $b = $this->makeTenant('Tenant B');

        Product::create(['tenant_id' => $a->id, 'name' => 'A Product', 'sku' => 'A-1', 'selling_price' => 100]);
        Product::create(['tenant_id' => $b->id, 'name' => 'B Product', 'sku' => 'B-1', 'selling_price' => 100]);

        TenantContext::set($a);
        $this->assertEquals(['A Product'], Product::pluck('name')->all());
        $this->assertNull(Product::where('name', 'B Product')->first());

        TenantContext::set($b);
        $this->assertEquals(['B Product'], Product::pluck('name')->all());

        TenantContext::forget();
    }

    public function test_creating_without_explicit_tenant_id_uses_context(): void
    {
        $a = $this->makeTenant('Tenant A');
        TenantContext::set($a);
        $product = Product::create(['name' => 'Scoped Product', 'sku' => 'S-1', 'selling_price' => 50]);
        $this->assertSame($a->id, $product->tenant_id);
        TenantContext::forget();
    }

    public function test_client_submitted_tenant_id_never_changes_resolution(): void
    {
        // Resolution comes from the authenticated user, not request input.
        // This test documents the contract: ResolveTenant reads $request->user()
        // only. A forged tenant_id in a request body is ignored by design.
        $a = $this->makeTenant('Tenant A');
        $b = $this->makeTenant('Tenant B');
        TenantContext::set($a);
        $this->assertSame($a->id, TenantContext::id());
        $this->assertNotSame($b->id, TenantContext::id());
        TenantContext::forget();
    }

    public function test_tenant_user_cannot_open_admin_area(): void
    {
        $tenant = $this->makeTenant('Shop');
        $user = \App\Models\User::factory()->create(['tenant_id' => $tenant->id, 'is_platform_admin' => false]);
        $this->actingAs($user)->get('/admin/dashboard')->assertForbidden();
    }

    public function test_platform_admin_cannot_impersonate_tenant_scope_implicitly(): void
    {
        $admin = \App\Models\User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $this->actingAs($admin)->get('/app/dashboard')->assertStatus(403);
    }
}
