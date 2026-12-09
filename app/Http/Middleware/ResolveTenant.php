<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

/** Resolves the tenant from the authenticated user only. Never from input. */
final class ResolveTenant
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        // Always resolve explicitly: a platform admin (or guest) must clear
        // any previously resolved tenant so context can never leak across
        // requests (or, in tests, across requests in one process).
        TenantContext::set($user && ! $user->isPlatformAdmin() && $user->tenant_id ? $user->tenant : null);
        return $next($request);
    }
}
