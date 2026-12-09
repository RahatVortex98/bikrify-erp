<?php

namespace Tests\Feature;

use App\Models\IndustryProfile;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class IndustryAndHybridTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function owner(): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'secret-password',
            'business_name' => 'Hybrid Shop', 'industry_slug' => 'grocery', 'plan_slug' => 'professional',
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        return [$tenant, $owner->fresh()];
    }

    public function test_admin_can_edit_industry_profile_modules_and_behaviour(): void
    {
        $admin = User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $this->actingAs($admin);
        $profile = IndustryProfile::where('slug', 'grocery')->firstOrFail();
        Livewire::test(\App\Livewire\Admin\IndustryProfileManager::class)
            ->call('edit', $profile->id)
            ->set('selectedModules', ['pos', 'products', 'inventory', 'expiry'])
            ->set('selectedBehaviours', ['expiry_tracked', 'fefo'])
            ->call('save')
            ->assertHasNoErrors();
        $fresh = $profile->fresh();
        $this->assertContains('expiry', $fresh->modules);
        $this->assertContains('fefo', $fresh->inventory_behaviour);
        $this->assertDatabaseHas('audit_logs', ['action' => 'industry_profile.updated']);
    }

    public function test_tenant_can_change_industry_and_records_are_preserved(): void
    {
        [$tenant, $owner] = $this->owner();
        \App\Models\Product::create(['tenant_id' => $tenant->id, 'name' => 'Milk', 'selling_price' => 90, 'purchase_price' => 70]);
        $this->actingAs($owner);
        $response = $this->patch(route('app.settings.industry'), [
            'industry_slug' => 'pharmacy', 'hybrid_slugs' => ['grocery'],
        ]);
        $response->assertRedirect();
        $fresh = $tenant->fresh();
        $this->assertSame('pharmacy', $fresh->industryProfile->slug);
        $this->assertSame(['grocery'], $fresh->hybridIndustrySlugs());
        $this->assertDatabaseHas('products', ['tenant_id' => $tenant->id, 'name' => 'Milk']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'tenant.industry_changed', 'tenant_id' => $tenant->id]);
    }

    public function test_hybrid_capabilities_only_expose_entitled_modules(): void
    {
        // Basic plan tenant: hybrid pharmacy capability keys exist in the
        // profile, but the pharmacy module itself is not entitled.
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'basic@example.test', 'password' => 'secret-password',
            'business_name' => 'Basic Shop', 'industry_slug' => 'grocery', 'plan_slug' => 'basic',
        ]);
        $tenant->setSetting('hybrid_industries', json_encode(['pharmacy']));
        $caps = $tenant->fresh()->capabilityModuleKeys();
        $this->assertContains('pharmacy', $caps); // capability offered by profile
        $this->assertFalse(app(\App\Services\EntitlementService::class)->moduleEnabled($tenant->fresh(), 'pharmacy')); // but not entitled
    }

    public function test_settings_profile_update_and_logo_validation(): void
    {
        [$tenant, $owner] = $this->owner();
        $this->actingAs($owner);
        $this->patch(route('app.settings.update'), [
            'name' => 'Hybrid Shop Ltd', 'phone' => '01800000000', 'country' => 'Bangladesh',
            'currency' => 'BDT', 'timezone' => 'Asia/Dhaka',
        ])->assertRedirect();
        $this->assertSame('Hybrid Shop Ltd', $tenant->fresh()->name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'tenant.profile_updated']);

        // Non-image upload is rejected.
        $file = \Illuminate\Http\UploadedFile::fake()->create('logo.exe', 10, 'application/octet-stream');
        $this->patch(route('app.settings.update'), [
            'name' => 'Hybrid Shop Ltd', 'country' => 'Bangladesh', 'currency' => 'BDT',
            'timezone' => 'Asia/Dhaka', 'logo' => $file,
        ])->assertSessionHasErrors('logo');

        // Valid image upload stores privately and is served only to the tenant.
        $image = \Illuminate\Http\UploadedFile::fake()->image('logo.png', 100, 100);
        $this->patch(route('app.settings.update'), [
            'name' => 'Hybrid Shop Ltd', 'country' => 'Bangladesh', 'currency' => 'BDT',
            'timezone' => 'Asia/Dhaka', 'logo' => $image,
        ])->assertRedirect();
        $this->assertNotNull($tenant->fresh()->logo_path);
        $this->assertStringStartsWith("tenants/{$tenant->id}/", $tenant->fresh()->logo_path);
        $this->get(route('app.logo'))->assertOk();
    }

    public function test_branch_creation_respects_package_limit(): void
    {
        // Basic plan: 1 branch. Creating a second must fail.
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'basic2@example.test', 'password' => 'secret-password',
            'business_name' => 'Limit Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($owner->fresh());
        $this->post(route('app.settings.branches.store'), ['name' => 'Second Branch'])->assertSessionHasErrors('name');
        $this->assertSame(1, $tenant->fresh()->branches()->count());
    }
}
