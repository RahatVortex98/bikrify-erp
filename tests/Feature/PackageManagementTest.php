<?php

namespace Tests\Feature;

use App\Livewire\Admin\PackageManager;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PackageManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function admin(): User
    {
        return User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true, 'role' => 'admin']);
    }

    private function tenant(): Tenant
    {
        return app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'secret-password',
            'business_name' => 'Pkg Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
    }

    public function test_tenant_user_cannot_open_package_manager(): void
    {
        $tenant = $this->tenant();
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($owner->fresh())->get(route('admin.packages'))->assertForbidden();
    }

    public function test_admin_can_create_package_with_modules_features_and_limits(): void
    {
        $this->actingAs($this->admin());
        Livewire::test(PackageManager::class)
            ->set('name', 'Growth')
            ->set('monthly_price', 3999)
            ->set('yearly_price', 39990)
            ->set('trial_days', 14)
            ->set('user_limit', 15)
            ->set('branch_limit', 4)
            ->set('product_limit', 8000)
            ->set('storage_limit_mb', 8192)
            ->set('grace_period_days', 7)
            ->set('discount_percent', 5)
            ->set('selectedModules', ['pos', 'products', 'inventory'])
            ->set('selectedFeatures', ['pos.barcode_scan'])
            ->call('save')
            ->assertHasNoErrors();

        $plan = SubscriptionPlan::where('slug', 'growth')->firstOrFail();
        $this->assertSame(15, $plan->user_limit);
        $this->assertTrue($plan->modules->contains('key', 'pos'));
        $this->assertTrue($plan->features->contains('key', 'pos.barcode_scan'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'plan.created']);
    }

    public function test_editing_package_resyncs_existing_subscribers_entitlements(): void
    {
        $tenant = $this->tenant();
        $plan = SubscriptionPlan::where('slug', 'basic')->firstOrFail();
        $this->assertFalse(app(\App\Services\EntitlementService::class)->moduleEnabled($tenant, 'accounting'));

        $this->actingAs($this->admin());
        Livewire::test(PackageManager::class)
            ->call('edit', $plan->id)
            ->set('selectedModules', ['dashboard', 'pos', 'products', 'inventory', 'accounting'])
            ->set('selectedFeatures', [])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(app(\App\Services\EntitlementService::class)->moduleEnabled($tenant->fresh(), 'accounting'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'plan.updated']);
    }

    public function test_deactivation_blocked_while_subscriptions_use_package(): void
    {
        $this->tenant();
        $plan = SubscriptionPlan::where('slug', 'basic')->firstOrFail();
        $this->actingAs($this->admin());
        Livewire::test(PackageManager::class)
            ->call('toggleActive', $plan->id)
            ->assertHasErrors('toggle');
        $this->assertTrue($plan->fresh()->is_active);
    }

    public function test_package_validation_rejects_negative_price_and_bad_limits(): void
    {
        $this->actingAs($this->admin());
        Livewire::test(PackageManager::class)
            ->set('name', 'Bad')
            ->set('monthly_price', -5)
            ->set('yearly_price', 0)
            ->set('user_limit', 0)
            ->call('save')
            ->assertHasErrors(['monthly_price', 'user_limit']);
        $this->assertDatabaseMissing('subscription_plans', ['name' => 'Bad']);
    }
}
