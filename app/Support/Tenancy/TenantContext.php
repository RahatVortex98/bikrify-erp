<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;

/**
 * Holds the tenant resolved for the current request / job.
 * Resolution is central: tenant users resolve from their own user record.
 * Client-submitted tenant_id is NEVER trusted for scoping.
 */
final class TenantContext
{
    private static ?Tenant $tenant = null;

    public static function set(?Tenant $tenant): void
    {
        self::$tenant = $tenant;
    }

    public static function get(): ?Tenant
    {
        return self::$tenant;
    }

    public static function id(): ?int
    {
        return self::$tenant?->id;
    }

    public static function hasTenant(): bool
    {
        return self::$tenant !== null;
    }

    public static function forget(): void
    {
        self::$tenant = null;
    }
}
