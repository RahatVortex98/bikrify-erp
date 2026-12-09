<?php

namespace App\Http\Middleware;

use App\Services\EntitlementService;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Usage: ->middleware('entitled:module,pos') or 'entitled:feature,pos.barcode_scan' */
final class EnsureEntitled
{
    public function handle(Request $request, Closure $next, string $type, string $key): Response
    {
        $tenant = TenantContext::get();
        $service = app(EntitlementService::class);
        $allowed = $tenant && ($type === 'module'
            ? $service->moduleEnabled($tenant, $key)
            : $service->featureEnabled($tenant, $key));

        if (! $allowed) {
            abort(403, 'This feature is not included in your package. Please upgrade or contact Bikrify.');
        }
        return $next($request);
    }
}
