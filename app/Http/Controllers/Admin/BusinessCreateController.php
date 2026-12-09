<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\IndustryProfile;
use App\Models\SubscriptionPlan;
use App\Services\AuditService;
use App\Services\TenantService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

final class BusinessCreateController extends Controller
{
    public function create()
    {
        return view('admin.business-create', [
            'profiles' => IndustryProfile::where('is_active', true)->orderBy('sort_order')->get(),
            'plans' => SubscriptionPlan::where('is_active', true)->where('is_archived', false)->orderBy('sort_order')->get(),
        ]);
    }

    public function store(Request $request, TenantService $tenants)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', Password::min(8)],
            'phone' => ['nullable', 'string', 'max:30'],
            'business_name' => ['required', 'string', 'max:255'],
            'industry_slug' => ['required', 'exists:industry_profiles,slug'],
            'plan_slug' => ['required', 'exists:subscription_plans,slug'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
        ]);
        $tenant = $tenants->registerTenant($data);
        AuditService::log('tenant.created_by_admin', $tenant->id, $request->user(), \App\Models\Tenant::class, $tenant->id, null, ['business' => $tenant->name], $request);
        return redirect()->route('admin.tenants.show', $tenant)->with('status', 'Business registered manually. Trial started; the owner should verify their email.');
    }
}
