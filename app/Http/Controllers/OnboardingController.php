<?php

namespace App\Http\Controllers;

final class OnboardingController extends Controller
{
    public function show()
    {
        $tenant = \App\Support\Tenancy\TenantContext::get();
        abort_unless($tenant, 403);
        abort_unless(auth()->user()->canManageTenant(), 403);
        return view('app.onboarding', [
            'tenant' => $tenant,
            'modules' => app(\App\Services\EntitlementService::class)->visibleModules($tenant),
            'plan' => app(\App\Services\EntitlementService::class)->currentPlan($tenant),
        ]);
    }
}
