<?php

namespace App\Services;

use App\Models\CustomAgreement;
use App\Models\ModuleRegistry;
use App\Models\Tenant;
use App\Models\TenantEntitlement;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 additions to the single entitlement engine:
 * custom-agreement sync + manual per-tenant grants/revokes.
 * Manual and agreement rows never overwrite plan rows; all three sources
 * coexist and `moduleEnabled`/`featureEnabled` check any enabled row.
 */
final class EntitlementManagerService
{
    /** Replace a tenant's agreement-derived entitlements with one agreement's set. */
    public function syncAgreementEntitlements(Tenant $tenant, CustomAgreement $agreement): void
    {
        DB::transaction(function () use ($tenant, $agreement): void {
            TenantEntitlement::where('tenant_id', $tenant->id)->where('source', 'custom_agreement')->delete();
            if (! $agreement->is_active) {
                return;
            }
            foreach ((array) ($agreement->modules ?? []) as $moduleKey) {
                TenantEntitlement::create([
                    'tenant_id' => $tenant->id, 'module_key' => $moduleKey,
                    'feature_key' => null, 'enabled' => true, 'source' => 'custom_agreement',
                    'expires_at' => $agreement->ends_at?->endOfDay(),
                ]);
            }
            foreach ((array) ($agreement->features ?? []) as $featureKey) {
                TenantEntitlement::create([
                    'tenant_id' => $tenant->id, 'module_key' => null,
                    'feature_key' => $featureKey, 'enabled' => true, 'source' => 'custom_agreement',
                    'expires_at' => $agreement->ends_at?->endOfDay(),
                ]);
            }
        });
    }

    public function syncActiveAgreement(Tenant $tenant): void
    {
        $agreement = CustomAgreement::where('tenant_id', $tenant->id)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()->toDateString()))
            ->latest()->first();
        if ($agreement) {
            $this->syncAgreementEntitlements($tenant, $agreement);
        } else {
            TenantEntitlement::where('tenant_id', $tenant->id)->where('source', 'custom_agreement')->delete();
        }
    }

    public function grantManual(Tenant $tenant, ?string $moduleKey, ?string $featureKey, $admin): TenantEntitlement
    {
        return DB::transaction(function () use ($tenant, $moduleKey, $featureKey, $admin): TenantEntitlement {
            $row = TenantEntitlement::updateOrCreate(
                ['tenant_id' => $tenant->id, 'module_key' => $moduleKey, 'feature_key' => $featureKey, 'source' => 'manual'],
                ['enabled' => true, 'expires_at' => null]
            );
            AuditService::log('entitlement.granted', $tenant->id, $admin, TenantEntitlement::class, $row->id, null, ['module_key' => $moduleKey, 'feature_key' => $featureKey]);
            return $row;
        });
    }

    public function revokeManual(TenantEntitlement $entitlement, $admin): void
    {
        abort_unless($entitlement->source === 'manual', 422, 'Only manually assigned entitlements can be revoked here.');
        $before = $entitlement->only(['module_key', 'feature_key', 'enabled']);
        $entitlement->update(['enabled' => false]);
        AuditService::log('entitlement.revoked', $entitlement->tenant_id, $admin, TenantEntitlement::class, $entitlement->id, $before, ['enabled' => false]);
    }

    /** All module keys the tenant may use, for the admin entitlement UI. */
    public function allModuleKeys(): array
    {
        return ModuleRegistry::where('is_active', true)->orderBy('sort_order')->pluck('key')->all();
    }
}
