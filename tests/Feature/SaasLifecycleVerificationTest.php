<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 10: disabled-module blocking (URL + backend) and suspension/reactivation. */
class SaasLifecycleVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
    }

    private function tenant(string $industry, string $plan): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Life', 'email' => 'life-'.uniqid().'@example.com', 'password' => 'password123',
            'business_name' => 'Life Co', 'industry_slug' => $industry, 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();

        return [$tenant, $owner];
    }

    public function test_disabled_accounting_module_blocks_url_and_backend()
    {
        [$tenant, $owner] = $this->tenant('general_retail', 'basic');
        $this->assertFalse(app(EntitlementService::class)->moduleEnabled($tenant, 'accounting'));
        $this->actingAs($owner)->get(route('app.accounting'))->assertForbidden();
    }

    public function test_disabled_pharmacy_module_blocks_url()
    {
        [$tenant, $owner] = $this->tenant('general_retail', 'professional');
        $this->assertFalse(app(EntitlementService::class)->moduleEnabled($tenant, 'pharmacy'));
        $this->actingAs($owner)->get(route('app.pharmacy'))->assertForbidden();
    }

    public function test_suspension_blocks_app_and_reactivation_restores_it()
    {
        [$tenant, $owner] = $this->tenant('general_retail', 'basic');
        $this->assertTrue(app(EntitlementService::class)->subscriptionUsable($tenant->fresh()));
        $tenant->update(['status' => Tenant::STATUS_SUSPENDED]);
        $this->assertFalse(app(EntitlementService::class)->subscriptionUsable($tenant->fresh()));
        // Fresh auth state: in tests the guard reuses the same user model
        // (with its cached tenant relation) across requests; production
        // resolves the user fresh per request.
        \App\Support\Tenancy\TenantContext::forget();
        $this->actingAs(User::findOrFail($owner->id))->get(route('app.dashboard'))->assertRedirect(route('billing.notice'));
        // Data is preserved while suspended.
        $this->assertSame(1, Tenant::where('id', $tenant->id)->count());
        $tenant->update(['status' => Tenant::STATUS_ACTIVE]);
        $this->assertTrue(app(EntitlementService::class)->subscriptionUsable($tenant->fresh()));
        \App\Support\Tenancy\TenantContext::forget();
        $this->actingAs(User::findOrFail($owner->id))->get(route('app.dashboard'))->assertOk();
    }
}
