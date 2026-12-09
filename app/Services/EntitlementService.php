<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantEntitlement;

/**
 * THE single entitlement engine. Controllers, middleware and views must use
 * this service — never hardcode plan checks. TenantEntitlement rows are the
 * effective grant set: plan-derived rows are synced on plan assignment, and
 * custom-agreement / manual rows override by source priority.
 */
final class EntitlementService
{
    /** Sync a tenant's plan-derived entitlements (keeps manual/custom rows). */
    public function syncPlanEntitlements(Tenant $tenant, SubscriptionPlan $plan): void
    {
        TenantEntitlement::where('tenant_id', $tenant->id)->where('source', 'plan')->delete();

        foreach ($plan->modules as $module) {
            TenantEntitlement::create([
                'tenant_id' => $tenant->id, 'module_key' => $module->key,
                'feature_key' => null, 'enabled' => true, 'source' => 'plan',
            ]);
        }
        foreach ($plan->features as $feature) {
            TenantEntitlement::create([
                'tenant_id' => $tenant->id, 'module_key' => null,
                'feature_key' => $feature->key, 'enabled' => true, 'source' => 'plan',
            ]);
        }
    }

    public function moduleEnabled(Tenant $tenant, string $moduleKey): bool
    {
        return TenantEntitlement::where('tenant_id', $tenant->id)
            ->where('module_key', $moduleKey)->where('enabled', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
    }

    public function featureEnabled(Tenant $tenant, string $featureKey): bool
    {
        return TenantEntitlement::where('tenant_id', $tenant->id)
            ->where('feature_key', $featureKey)->where('enabled', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
    }

    /** Effective limit: custom agreement (active) wins over the plan. */
    public function limit(Tenant $tenant, string $metric): int
    {
        $active = \App\Models\CustomAgreement::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()->toDateString()))
            ->latest()->first();

        $plan = $this->currentPlan($tenant);

        return match ($metric) {
            'users' => $active?->user_limit ?? $plan?->user_limit ?? 1,
            'branches' => $active?->branch_limit ?? $plan?->branch_limit ?? 1,
            'products' => $plan?->product_limit ?? 500,
            'storage_mb' => $active?->storage_limit_mb ?? $plan?->storage_limit_mb ?? 1024,
            default => 0,
        };
    }

    public function currentPlan(Tenant $tenant): ?SubscriptionPlan
    {
        $sub = $tenant->subscriptions()->latest()->first();
        return $sub?->plan;
    }

    public function currentSubscription(Tenant $tenant): ?Subscription
    {
        return $tenant->subscriptions()->latest()->first();
    }

    /** True when the tenant may still use the app (trial/active/grace + not suspended). */
    public function subscriptionUsable(Tenant $tenant): bool
    {
        if ($tenant->isSuspended()) {
            return false;
        }
        $sub = $this->currentSubscription($tenant);
        return $sub !== null && $sub->isUsable();
    }

    public function checkLimit(Tenant $tenant, string $metric, int $currentCount): bool
    {
        return $currentCount < $this->limit($tenant, $metric);
    }

    /** Modules the tenant may see in navigation, in registry order. */
    public function visibleModules(Tenant $tenant): array
    {
        $keys = TenantEntitlement::where('tenant_id', $tenant->id)
            ->where('enabled', true)->whereNotNull('module_key')
            ->pluck('module_key')->all();

        return \App\Models\ModuleRegistry::whereIn('key', $keys)
            ->where('is_active', true)->orderBy('sort_order')->get()->all();
    }
}
