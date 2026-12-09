<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Global scope: tenant-owned queries only ever see the current tenant's rows.
 * Super Admin requests (no TenantContext) must opt out explicitly via
 * withoutGlobalScope(TenantScope::class) in platform controllers, and every
 * such use is audited. There is no implicit "see everything" mode.
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (TenantContext::hasTenant()) {
            $builder->where($model->getTable().'.tenant_id', TenantContext::id());
        }
    }
}
