<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Branch authorization: the enforcement point for Phase 3 branch-level
 * reads and writes. Every branch-sensitive service method and controller
 * calls this — frontend filtering is never trusted.
 */
final class BranchAccess
{
    /** @throws AuthorizationException */
    public static function assertCanAccessBranch(User $user, int $branchId): Branch
    {
        $branch = Branch::withoutGlobalScopes()
            ->where('id', $branchId)
            ->where('tenant_id', $user->tenant_id)
            ->first();

        if (! $branch) {
            // Unknown branch, or another tenant's branch: indistinguishable.
            throw new AuthorizationException('Branch not found.');
        }

        if (! in_array($branch->id, $user->accessibleBranchIds(), true)) {
            throw new AuthorizationException('You do not have access to this branch.');
        }

        return $branch;
    }

    /** @throws AuthorizationException */
    public static function assertCanAccessWarehouse(User $user, int $warehouseId): Warehouse
    {
        $warehouse = Warehouse::withoutGlobalScopes()
            ->where('id', $warehouseId)
            ->where('tenant_id', $user->tenant_id)
            ->first();

        if (! $warehouse) {
            throw new AuthorizationException('Warehouse not found.');
        }

        self::assertCanAccessBranch($user, $warehouse->branch_id);

        return $warehouse;
    }

    /** Branches the user may work in, tenant-scoped. */
    public static function accessibleBranches(User $user): Builder
    {
        $ids = $user->accessibleBranchIds();

        return Branch::where('tenant_id', $user->tenant_id)->whereIn('id', $ids);
    }

    /** Warehouses inside branches the user may work in. */
    public static function accessibleWarehouses(User $user): Builder
    {
        return Warehouse::where('tenant_id', $user->tenant_id)
            ->whereIn('branch_id', $user->accessibleBranchIds());
    }
}
