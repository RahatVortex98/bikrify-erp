<?php

namespace App\Services;

use App\Models\IndustryProfile;
use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Tenant profile + business configuration. All writes are tenant-scoped:
 * the tenant comes from context, never from request input. Logo files live
 * under a per-tenant private path and are served only via a gated controller.
 */
final class TenantProfileService
{
    /**
     * @param  array<string,mixed>  $data  Validated profile fields.
     */
    public function updateProfile(Tenant $tenant, array $data, $actor, ?UploadedFile $logo = null): Tenant
    {
        return DB::transaction(function () use ($tenant, $data, $actor, $logo): Tenant {
            $before = $tenant->only(['name', 'email', 'phone', 'address', 'city', 'country', 'tax_id', 'currency', 'timezone']);

            if ($logo) {
                $path = $logo->storeAs(
                    "tenants/{$tenant->id}",
                    'logo.'.$logo->getClientOriginalExtension(),
                    'local'
                );
                $data['logo_path'] = $path;
            }

            $tenant->update($data);
            AuditService::log(
                'tenant.profile_updated', $tenant->id, $actor, Tenant::class, $tenant->id,
                $before, $tenant->fresh()->only(array_merge(array_keys($before), ['logo_path']))
            );
            return $tenant->fresh();
        });
    }

    public function logoUrl(Tenant $tenant): ?string
    {
        return $tenant->logo_path ? route('app.logo', [], false) : null;
    }

    /** Change primary industry. Existing records are preserved; only the profile changes. */
    public function changeIndustry(Tenant $tenant, IndustryProfile $profile, $actor): Tenant
    {
        return DB::transaction(function () use ($tenant, $profile, $actor): Tenant {
            $before = ['industry_profile_id' => $tenant->industry_profile_id];
            $tenant->update(['industry_profile_id' => $profile->id]);
            AuditService::log('tenant.industry_changed', $tenant->id, $actor, Tenant::class, $tenant->id, $before, ['industry_profile_id' => $profile->id, 'industry' => $profile->slug]);
            return $tenant->fresh();
        });
    }

    /**
     * Hybrid capabilities: extra industry slugs whose modules become visible
     * ONLY where the tenant is already entitled (plan/agreement/manual).
     */
    public function setHybridIndustries(Tenant $tenant, array $slugs, $actor, EntitlementService $entitlements): Tenant
    {
        $valid = IndustryProfile::whereIn('slug', $slugs)->where('is_active', true)->pluck('slug')->all();
        return DB::transaction(function () use ($tenant, $valid, $actor): Tenant {
            $before = ['hybrid_industries' => $tenant->setting('hybrid_industries')];
            $tenant->setSetting('hybrid_industries', json_encode(array_values($valid)));
            AuditService::log('tenant.hybrid_industries_updated', $tenant->id, $actor, Tenant::class, $tenant->id, $before, ['hybrid_industries' => json_encode(array_values($valid))]);
            return $tenant->fresh();
        });
    }

    public function serveLogo(Tenant $tenant): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless($tenant->logo_path && Storage::disk('local')->exists($tenant->logo_path), 404);
        return Storage::disk('local')->response($tenant->logo_path);
    }
}
