<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\SubscriptionService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EntitlementAndSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    public function test_registration_creates_tenant_owner_branch_and_trial(): void
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Rahim Uddin', 'email' => 'rahim@example.test', 'password' => 'secret-password',
            'business_name' => 'Rahim Grocery', 'industry_slug' => 'grocery', 'plan_slug' => 'basic',
            'phone' => '01700000000', 'city' => 'Dhaka',
        ]);

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'name' => 'Rahim Grocery']);
        $this->assertDatabaseHas('users', ['tenant_id' => $tenant->id, 'email' => 'rahim@example.test', 'role' => 'owner']);
        $this->assertDatabaseHas('branches', ['tenant_id' => $tenant->id, 'is_main' => true]);
        $this->assertDatabaseHas('warehouses', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('subscriptions', ['tenant_id' => $tenant->id, 'status' => Subscription::STATUS_TRIAL]);
        $this->assertTrue(app(EntitlementService::class)->moduleEnabled($tenant, 'pos'));
        $this->assertFalse(app(EntitlementService::class)->moduleEnabled($tenant, 'accounting'));
        $this->assertSame(3, app(EntitlementService::class)->limit($tenant, 'users'));
    }

    public function test_professional_plan_enables_accounting_and_hr_but_not_pharmacy(): void
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'pro@example.test', 'password' => 'secret-password',
            'business_name' => 'Pro Traders', 'industry_slug' => 'wholesale', 'plan_slug' => 'professional',
        ]);
        $svc = app(EntitlementService::class);
        $this->assertTrue($svc->moduleEnabled($tenant, 'accounting'));
        $this->assertTrue($svc->featureEnabled($tenant, 'accounting.journals'));
        $this->assertFalse($svc->moduleEnabled($tenant, 'pharmacy'));
        $this->assertFalse($svc->featureEnabled($tenant, 'inventory.fefo'));
    }

    public function test_payment_approval_activates_subscription_and_syncs_entitlements(): void
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'pay@example.test', 'password' => 'secret-password',
            'business_name' => 'Pay Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
        $admin = User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $plan = SubscriptionPlan::where('slug', 'sme')->first();
        $payment = SubscriptionPayment::create([
            'tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'method' => 'bkash',
            'amount' => 2499, 'transaction_reference' => 'TRX123', 'status' => 'pending',
        ]);

        $sub = app(SubscriptionService::class)->approvePayment($payment, $admin, 'Verified');

        $this->assertSame(Subscription::STATUS_ACTIVE, $sub->status);
        $this->assertSame($plan->id, $sub->plan_id);
        $this->assertTrue(app(EntitlementService::class)->moduleEnabled($tenant, 'branches'));
        $this->assertDatabaseHas('subscription_histories', ['subscription_id' => $sub->id, 'to_status' => 'active']);
    }

    public function test_expired_subscription_moves_to_grace_then_expired_and_data_preserved(): void
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'exp@example.test', 'password' => 'secret-password',
            'business_name' => 'Exp Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
        $sub = $tenant->subscriptions()->first();
        $sub->update(['ends_at' => now()->subDay()]);

        $moved = app(SubscriptionService::class)->advanceExpired();
        $this->assertSame(1, $moved['grace']);
        $this->assertSame(Subscription::STATUS_GRACE, $sub->fresh()->status);

        $sub->update(['grace_ends_at' => now()->subDay()]);
        $moved = app(SubscriptionService::class)->advanceExpired();
        $this->assertSame(1, $moved['expired']);
        $this->assertSame(Subscription::STATUS_EXPIRED, $sub->fresh()->status);
        // Data preserved: tenant + subscription history still exist.
        $this->assertDatabaseHas('tenants', ['id' => $tenant->id]);
        $this->assertDatabaseHas('subscription_histories', ['subscription_id' => $sub->id]);
        $this->assertFalse(app(EntitlementService::class)->subscriptionUsable($tenant));
    }

    public function test_usage_limit_check(): void
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'lim@example.test', 'password' => 'secret-password',
            'business_name' => 'Lim Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
        $svc = app(EntitlementService::class);
        $this->assertTrue($svc->checkLimit($tenant, 'users', 2));
        $this->assertFalse($svc->checkLimit($tenant, 'users', 3));
    }
}
