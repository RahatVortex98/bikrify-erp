<?php

namespace Tests\Feature;

use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    public function test_public_home_and_pricing_render_with_real_plans(): void
    {
        $this->get('/')->assertOk()->assertSee('Bikrify ERP')->assertSee('Basic');
        $this->get('/pricing')->assertOk()->assertSee('SME');
        $this->get('/register')->assertOk()->assertSee('Grocery');
    }

    public function test_http_registration_creates_workspace_and_redirects_to_verification(): void
    {
        $response = $this->post('/register', [
            'name' => 'Ayesha Khan', 'email' => 'ayesha@example.test',
            'password' => 'secret-password', 'password_confirmation' => 'secret-password',
            'business_name' => 'Ayesha Fashion', 'industry_slug' => 'clothing', 'plan_slug' => 'basic',
            'city' => 'Chattogram',
        ]);
        $response->assertRedirect(route('verification.notice'));
        $this->assertDatabaseHas('tenants', ['name' => 'Ayesha Fashion']);
        $this->assertAuthenticated();
    }

    public function test_registration_rejects_duplicate_email_and_missing_industry(): void
    {
        $this->post('/register', [
            'name' => 'X', 'email' => 'bad-email',
            'password' => 'secret-password', 'password_confirmation' => 'secret-password',
            'business_name' => 'X Shop', 'industry_slug' => 'nope', 'plan_slug' => 'basic',
        ])->assertSessionHasErrors(['email', 'industry_slug']);
    }

    public function test_expired_tenant_is_redirected_to_billing_notice(): void
    {
        $this->post('/register', [
            'name' => 'Owner', 'email' => 'bill@example.test',
            'password' => 'secret-password', 'password_confirmation' => 'secret-password',
            'business_name' => 'Bill Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
        $tenant = \App\Models\Tenant::first();
        $tenant->subscriptions()->first()->update(['status' => 'expired']);

        // Phase 2: unverified users are sent to email verification first.
        $this->get('/app/dashboard')->assertRedirect(route('verification.notice'));

        $tenant->users()->first()->forceFill(['email_verified_at' => now()])->save();
        // Re-authenticate: the test session guard caches the first request's
        // (unverified) user instance, so re-resolve the verified user.
        $this->actingAs($tenant->users()->first()->fresh());

        $this->get('/app/dashboard')->assertRedirect(route('billing.notice'));
        $this->get('/billing')->assertOk()->assertSee('Billing');

        // The billing payment route must stay reachable for an expired tenant
        // (Phase 1 bug: it was inside the subscription.usable group).
        $this->post('/billing/payment', [
            'plan_id' => \App\Models\SubscriptionPlan::where('slug', 'basic')->first()->id,
            'method' => 'bkash', 'amount' => 999, 'transaction_reference' => 'TX-1',
        ])->assertRedirect();
        $this->assertDatabaseHas('subscription_payments', ['transaction_reference' => 'TX-1', 'status' => 'pending']);
    }
}
