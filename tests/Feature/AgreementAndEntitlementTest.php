<?php

namespace Tests\Feature;

use App\Livewire\Admin\TenantEntitlements;
use App\Models\Tenant;
use App\Models\TenantEntitlement;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AgreementAndEntitlementTest extends TestCase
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
            'business_name' => 'Ent Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
    }

    public function test_custom_agreement_syncs_entitlements_and_manual_grant_works(): void
    {
        $tenant = $this->tenant();
        $entitlements = app(EntitlementService::class);
        $this->assertFalse($entitlements->moduleEnabled($tenant, 'pharmacy'));
        $this->assertFalse($entitlements->featureEnabled($tenant, 'inventory.fefo'));

        $this->actingAs($this->admin());
        Livewire::test(TenantEntitlements::class, ['tenantId' => $tenant->id])
            ->set('agreementName', 'Enterprise deal')
            ->set('agreementPrice', 25000)
            ->set('agreementModules', ['pharmacy'])
            ->set('agreementFeatures', ['inventory.fefo'])
            ->set('agreementUserLimit', 50)
            ->call('saveAgreement')
            ->assertHasNoErrors();

        $this->assertTrue($entitlements->moduleEnabled($tenant->fresh(), 'pharmacy'));
        $this->assertTrue($entitlements->featureEnabled($tenant->fresh(), 'inventory.fefo'));
        $this->assertDatabaseHas('custom_agreements', ['tenant_id' => $tenant->id, 'name' => 'Enterprise deal']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'custom_agreement.saved']);

        // Manual grant + revoke for a module not in plan/agreement.
        Livewire::test(TenantEntitlements::class, ['tenantId' => $tenant->id])
            ->call('grantModule', 'wholesale');
        $this->assertTrue($entitlements->moduleEnabled($tenant->fresh(), 'wholesale'));
        $row = TenantEntitlement::where('tenant_id', $tenant->id)->where('source', 'manual')->where('module_key', 'wholesale')->firstOrFail();
        Livewire::test(TenantEntitlements::class, ['tenantId' => $tenant->id])
            ->call('revokeManual', $row->id);
        $this->assertFalse($entitlements->moduleEnabled($tenant->fresh(), 'wholesale'));
    }

    public function test_deactivating_agreement_removes_agreement_entitlements(): void
    {
        $tenant = $this->tenant();
        $this->actingAs($this->admin());
        $component = Livewire::test(TenantEntitlements::class, ['tenantId' => $tenant->id])
            ->set('agreementName', 'Deal')
            ->set('agreementPrice', 1000)
            ->set('agreementModules', ['pharmacy'])
            ->call('saveAgreement');
        $agreementId = $component->get('agreementId');
        $this->assertTrue(app(EntitlementService::class)->moduleEnabled($tenant->fresh(), 'pharmacy'));

        Livewire::test(TenantEntitlements::class, ['tenantId' => $tenant->id])
            ->set('agreementId', $agreementId)
            ->set('agreementName', 'Deal')
            ->set('agreementPrice', 1000)
            ->set('agreementModules', ['pharmacy'])
            ->set('agreementActive', false)
            ->call('saveAgreement')
            ->assertHasNoErrors();
        $this->assertFalse(app(EntitlementService::class)->moduleEnabled($tenant->fresh(), 'pharmacy'));
    }

    public function test_tenant_cannot_access_entitlement_manager_routes(): void
    {
        $tenant = $this->tenant();
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($owner->fresh())->get(route('admin.tenants.show', $tenant))->assertForbidden();
    }
}
