<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;

final class AuditService
{
    public static function log(
        string $action,
        ?int $tenantId,
        $user,
        ?string $auditableType = null,
        $auditableId = null,
        ?array $before = null,
        ?array $after = null,
        ?Request $request = null,
    ): void {
        AuditLog::create([
            'tenant_id' => $tenantId,
            'user_id' => $user?->id,
            'actor_type' => $user?->is_platform_admin ? 'platform_admin' : 'user',
            'action' => $action,
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId,
            'before' => $before,
            'after' => $after,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);
    }
}
