<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Model;

/**
 * Attach to every tenant-owned model. Auto-fills tenant_id on create from the
 * resolved context and applies TenantScope. Models used by Super Admin for
 * cross-tenant reporting must NOT use this trait.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            if (empty($model->tenant_id) && TenantContext::hasTenant()) {
                $model->tenant_id = TenantContext::id();
            }
        });
    }

    public function tenant()
    {
        return $this->belongsTo(\App\Models\Tenant::class);
    }
}
