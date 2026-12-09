<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\IndustryProfile;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates a tenant + owner + main branch/warehouse + trial subscription
 * atomically. Registration never asks for an email-account password and
 * never stores one — only the user's own Bikrify password (hashed).
 */
final class TenantService
{
    public function __construct(
        private SubscriptionService $subscriptions,
        private EntitlementService $entitlements,
        private AccountingService $accounting,
    ) {}

    /**
     * @param  array{name:string,email:string,password:string,phone?:string,business_name:string,industry_slug:string,plan_slug:string,address?:string,city?:string}  $data
     */
    public function registerTenant(array $data): Tenant
    {
        return DB::transaction(function () use ($data): Tenant {
            $profile = IndustryProfile::where('slug', $data['industry_slug'])->where('is_active', true)->firstOrFail();
            $plan = SubscriptionPlan::where('slug', $data['plan_slug'])->where('is_active', true)->where('is_archived', false)->firstOrFail();

            $tenant = Tenant::create([
                'name' => $data['business_name'],
                'slug' => $this->uniqueSlug($data['business_name']),
                'industry_profile_id' => $profile->id,
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'country' => 'Bangladesh',
                'currency' => 'BDT',
                'timezone' => 'Asia/Dhaka',
                'status' => Tenant::STATUS_ACTIVE,
            ]);

            $owner = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'tenant_id' => $tenant->id,
                'role' => 'owner',
                'phone' => $data['phone'] ?? null,
            ]);

            $branch = Branch::create([
                'tenant_id' => $tenant->id, 'name' => 'Main Branch',
                'address' => $data['address'] ?? null, 'city' => $data['city'] ?? null,
                'phone' => $data['phone'] ?? null, 'is_main' => true,
            ]);
            Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Main Warehouse']);

            Role::create(['tenant_id' => $tenant->id, 'name' => 'Owner', 'slug' => 'owner', 'is_system' => true]);
            Role::create(['tenant_id' => $tenant->id, 'name' => 'Manager', 'slug' => 'manager', 'is_system' => true]);
            Role::create(['tenant_id' => $tenant->id, 'name' => 'Cashier', 'slug' => 'cashier', 'is_system' => true]);

            $this->subscriptions->startTrial($tenant, $plan);

            // Every tenant starts with the default chart of accounts,
            // fiscal year and mappings, so automatic postings never
            // fail on a missing setup. Access remains entitlement-gated.
            $this->accounting->ensureChartOfAccounts($tenant);

            AuditService::log('tenant.registered', $tenant->id, $owner, Tenant::class, $tenant->id, null, ['plan' => $plan->slug, 'industry' => $profile->slug]);

            return $tenant;
        });
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'business';
        $slug = $base;
        $i = 2;
        while (Tenant::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }
        return $slug;
    }
}
