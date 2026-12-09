<?php

namespace App\Http\Middleware;

use App\Services\EntitlementService;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureSubscriptionUsable
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = TenantContext::get();
        if ($tenant && ! app(EntitlementService::class)->subscriptionUsable($tenant)) {
            return redirect()->route('billing.notice')
                ->with('error', 'Your subscription is not active. Please renew to continue using Bikrify ERP. Your data is preserved.');
        }
        return $next($request);
    }
}
