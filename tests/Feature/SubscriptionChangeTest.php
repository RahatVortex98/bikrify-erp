<?php

namespace Tests\Feature;

use App\Models\SubscriptionChangeRequest;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SubscriptionService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function setupTenant(string $plan = 'basic'): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'secret-password',
            'business_name' => 'Change Shop', 'industry_slug' => 'general_retail', 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        return [$tenant, $owner->fresh()];
    }

    private function admin(): User
    {
        return User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
    }

    public function test_upgrade_request_creates_pending_payment_and_change_request(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->actingAs($owner);
        $sme = SubscriptionPlan::where('slug', 'sme')->firstOrFail();
        $this->post(route('app.billing.change-plan.store'), [
            'plan_id' => $sme->id, 'billing_cycle' => 'monthly', 'method' => 'bkash',
            'amount' => 2499, 'transaction_reference' => 'UPG-1',
        ])->assertRedirect(route('app.billing.history'));
        $this->assertDatabaseHas('subscription_change_requests', ['tenant_id' => $tenant->id, 'to_plan_id' => $sme->id, 'status' => 'pending']);
        $this->assertDatabaseHas('subscription_payments', ['tenant_id' => $tenant->id, 'status' => 'pending', 'transaction_reference' => 'UPG-1']);
        // Plan has NOT changed yet — approval is required.
        $this->assertSame('basic', app(\App\Services\EntitlementService::class)->currentPlan($tenant->fresh())->slug);
    }

    public function test_admin_approving_change_request_applies_new_plan_and_history(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->actingAs($owner);
        $sme = SubscriptionPlan::where('slug', 'sme')->firstOrFail();
        $this->post(route('app.billing.change-plan.store'), [
            'plan_id' => $sme->id, 'billing_cycle' => 'monthly', 'method' => 'bkash', 'amount' => 2499,
        ]);
        $request = SubscriptionChangeRequest::where('tenant_id', $tenant->id)->firstOrFail();

        $this->actingAs($this->admin());
        $this->post(route('admin.change-requests.review', $request), ['decision' => 'approved', 'review_note' => 'Verified'])->assertRedirect();
        $fresh = $tenant->fresh();
        $this->assertSame('sme', app(\App\Services\EntitlementService::class)->currentPlan($fresh)->slug);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertDatabaseHas('subscription_histories', ['tenant_id' => $tenant->id, 'to_status' => 'active']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'subscription.plan_changed', 'tenant_id' => $tenant->id]);
    }

    public function test_payment_review_applies_linked_plan_change(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->actingAs($owner);
        $sme = SubscriptionPlan::where('slug', 'sme')->firstOrFail();
        $this->post(route('app.billing.change-plan.store'), [
            'plan_id' => $sme->id, 'billing_cycle' => 'monthly', 'method' => 'bkash', 'amount' => 2499,
        ]);
        $payment = SubscriptionPayment::where('tenant_id', $tenant->id)->firstOrFail();
        $this->actingAs($this->admin());
        $this->post(route('admin.payments.review', $payment), ['decision' => 'approved'])->assertRedirect();
        $this->assertSame('sme', app(\App\Services\EntitlementService::class)->currentPlan($tenant->fresh())->slug);
        $this->assertSame('approved', SubscriptionChangeRequest::where('tenant_id', $tenant->id)->first()->status);
    }

    public function test_downgrade_blocked_when_usage_exceeds_new_limits(): void
    {
        // SME tenant with 2 branches cannot downgrade to Basic (1 branch).
        [$tenant, $owner] = $this->setupTenant('sme');
        \App\Models\Branch::create(['tenant_id' => $tenant->id, 'name' => 'Second Branch']);
        $this->actingAs($owner);
        $basic = SubscriptionPlan::where('slug', 'basic')->firstOrFail();
        $this->post(route('app.billing.change-plan.store'), [
            'plan_id' => $basic->id, 'billing_cycle' => 'monthly', 'method' => 'cash', 'amount' => 999,
        ])->assertSessionHasErrors('plan_id');
        $this->assertDatabaseMissing('subscription_change_requests', ['tenant_id' => $tenant->id, 'to_plan_id' => $basic->id]);

        // Admin direct assignment is blocked the same way.
        $this->actingAs($this->admin());
        $this->post(route('admin.tenants.assign-plan', $tenant), [
            'plan_id' => $basic->id, 'billing_cycle' => 'monthly',
        ])->assertSessionHasErrors('plan_id');
        $this->assertSame('sme', app(\App\Services\EntitlementService::class)->currentPlan($tenant->fresh())->slug);
    }

    public function test_tenant_cannot_cancel_another_tenants_change_request(): void
    {
        [$tenantA, $ownerA] = $this->setupTenant();
        $tenantB = app(TenantService::class)->registerTenant([
            'name' => 'Other', 'email' => 'other@example.test', 'password' => 'secret-password',
            'business_name' => 'Other Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
        $service = app(SubscriptionService::class);
        $sme = SubscriptionPlan::where('slug', 'sme')->firstOrFail();
        $requestB = $service->requestPlanChange($tenantB, $sme, 'monthly', $tenantB->users()->first(), ['method' => 'bkash', 'amount' => 2499]);

        $this->actingAs($ownerA);
        $this->post(route('app.billing.change-plan.cancel'), ['request_id' => $requestB->id])->assertNotFound();
        $this->assertSame('pending', $requestB->fresh()->status);
    }

    public function test_billing_history_shows_only_own_records(): void
    {
        [$tenantA, $ownerA] = $this->setupTenant();
        $tenantB = app(TenantService::class)->registerTenant([
            'name' => 'Other', 'email' => 'other2@example.test', 'password' => 'secret-password',
            'business_name' => 'Other Shop 2', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
        SubscriptionPayment::create(['tenant_id' => $tenantB->id, 'plan_id' => SubscriptionPlan::where('slug', 'basic')->first()->id, 'method' => 'bkash', 'amount' => 999, 'status' => 'pending', 'transaction_reference' => 'SECRET-REF']);
        $this->actingAs($ownerA);
        $this->get(route('app.billing.history'))->assertOk()->assertDontSee('SECRET-REF');
    }
}
