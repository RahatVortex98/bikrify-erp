<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvitationService;
use App\Services\TenantService;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditAndInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    private function setupTenant(): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'secret-password',
            'business_name' => 'Audit Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'sme',
        ]);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        return [$tenant, $owner->fresh()];
    }

    public function test_audit_log_records_key_actions_without_secrets(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $this->actingAs($owner);
        $this->patch(route('app.settings.update'), [
            'name' => 'Audit Shop Ltd', 'country' => 'Bangladesh', 'currency' => 'BDT', 'timezone' => 'Asia/Dhaka',
        ]);
        $log = \App\Models\AuditLog::where('action', 'tenant.profile_updated')->firstOrFail();
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame($owner->id, $log->user_id);
        $this->assertStringNotContainsString('secret-password', json_encode($log->toArray()));

        // Admin audit log page is platform-only.
        $admin = User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $this->actingAs($admin)->get(route('admin.audit-logs'))->assertOk()->assertSee('tenant.profile_updated');
        $this->actingAs($owner)->get(route('admin.audit-logs'))->assertForbidden();
    }

    public function test_invitation_flow_creates_user_in_correct_tenant_only(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $service = app(InvitationService::class);
        $result = $service->invite($tenant, 'teammate@example.test', 'cashier', $owner, app(\App\Services\EntitlementService::class));
        $plain = $result['plainToken'];

        $this->get(route('invitations.accept', ['token' => $plain]))->assertOk()->assertSee('Audit Shop');
        $response = $this->post(route('invitations.accept', ['token' => $plain]), [
            'name' => 'Teammate', 'email' => 'teammate@example.test',
            'password' => 'secret-password', 'password_confirmation' => 'secret-password',
        ]);
        $response->assertRedirect(route('app.dashboard'));
        $user = User::where('email', 'teammate@example.test')->firstOrFail();
        $this->assertSame($tenant->id, $user->tenant_id);
        $this->assertSame('cashier', $user->role);
        $this->assertNotNull($result['invitation']->fresh()->accepted_at);

        // Token is single-use.
        $this->get(route('invitations.accept', ['token' => $plain]))->assertOk()->assertSee('not valid');
    }

    public function test_invitation_rejects_wrong_email_and_expired_token(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $service = app(InvitationService::class);
        $result = $service->invite($tenant, 'invited@example.test', 'staff', $owner, app(\App\Services\EntitlementService::class));
        $this->post(route('invitations.accept', ['token' => $result['plainToken']]), [
            'name' => 'Wrong', 'email' => 'someone-else@example.test',
            'password' => 'secret-password', 'password_confirmation' => 'secret-password',
        ])->assertSessionHasErrors('email');

        $result['invitation']->update(['expires_at' => now()->subDay()]);
        $this->get(route('invitations.accept', ['token' => $result['plainToken']]))->assertOk()->assertSee('not valid');
        $this->assertFalse($result['invitation']->fresh()->isUsable());
    }

    public function test_invitation_respects_user_limit(): void
    {
        // Basic plan = 3 users. Owner + 2 invites = at limit; 3rd invite fails.
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'limit@example.test', 'password' => 'secret-password',
            'business_name' => 'Limit Invites', 'industry_slug' => 'general_retail', 'plan_slug' => 'basic',
        ]);
        $owner = $tenant->users()->first();
        $service = app(InvitationService::class);
        $entitlements = app(\App\Services\EntitlementService::class);
        $service->invite($tenant, 'a@example.test', 'staff', $owner, $entitlements);
        $service->invite($tenant, 'b@example.test', 'staff', $owner, $entitlements);
        $this->expectException(\InvalidArgumentException::class);
        $service->invite($tenant, 'c@example.test', 'staff', $owner, $entitlements);
    }

    public function test_branch_assignments_are_tenant_scoped_and_owner_protected(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $other = app(TenantService::class)->registerTenant([
            'name' => 'Other', 'email' => 'other@example.test', 'password' => 'secret-password',
            'business_name' => 'Foreign Shop', 'industry_slug' => 'general_retail', 'plan_slug' => 'sme',
        ]);
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.test', 'password' => bcrypt('secret-password'), 'tenant_id' => $tenant->id, 'role' => 'staff', 'email_verified_at' => now()]);
        $foreignBranch = $other->branches()->first();
        $ownBranch = $tenant->branches()->first();

        $this->actingAs($owner);
        // Foreign branch ID is silently dropped; only own branch is assigned.
        $this->post(route('app.settings.team.branches'), ['user_id' => $staff->id, 'branch_ids' => [$foreignBranch->id, $ownBranch->id]])->assertRedirect();
        $this->assertSame([$ownBranch->id], $staff->fresh()->accessibleBranchIds());

        // Owner's own assignments cannot be changed here; owner cannot be suspended.
        $this->post(route('app.settings.team.branches'), ['user_id' => $owner->id, 'branch_ids' => []])->assertSessionHasErrors('user_id');
        $this->post(route('app.settings.team.status'), ['user_id' => $owner->id, 'status' => 'suspended'])->assertSessionHasErrors('user_id');
    }

    public function test_demo_request_is_persisted_and_admin_can_review(): void
    {
        $this->post(route('demo.request'), [
            'name' => 'Demo Person', 'email' => 'demo@example.test', 'business_name' => 'Demo Co', 'phone' => '017',
        ])->assertRedirect();
        $this->assertDatabaseHas('demo_requests', ['email' => 'demo@example.test', 'status' => 'new']);
        $admin = User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $this->actingAs($admin)->get(route('admin.demo-requests'))->assertOk()->assertSee('Demo Co');
    }

    public function test_admin_manual_business_registration_creates_full_workspace(): void
    {
        $admin = User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $this->actingAs($admin);
        $this->post(route('admin.tenants.store'), [
            'name' => 'Manual Owner', 'email' => 'manual@example.test', 'password' => 'secret-password',
            'business_name' => 'Manual Shop', 'industry_slug' => 'clothing', 'plan_slug' => 'basic',
        ])->assertRedirect();
        $tenant = Tenant::where('name', 'Manual Shop')->firstOrFail();
        $this->assertSame(1, $tenant->branches()->count());
        $this->assertSame(1, $tenant->warehouses()->count());
        $this->assertSame('trial', $tenant->subscriptions()->first()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'tenant.created_by_admin', 'tenant_id' => $tenant->id]);
    }
}
