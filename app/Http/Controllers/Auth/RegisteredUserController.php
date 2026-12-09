<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\IndustryProfile;
use App\Models\SubscriptionPlan;
use App\Services\TenantService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

final class RegisteredUserController extends Controller
{
    public function create(Request $request)
    {
        return view('auth.register', [
            'profiles' => IndustryProfile::where('is_active', true)->orderBy('sort_order')->get(),
            'plans' => SubscriptionPlan::where('is_active', true)->where('is_archived', false)->orderBy('sort_order')->get(),
            'selectedPlan' => $request->query('plan'),
            'selectedIndustry' => $request->query('industry'),
        ]);
    }

    public function store(Request $request, TenantService $tenants)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'phone' => ['nullable', 'string', 'max:30'],
            'business_name' => ['required', 'string', 'max:255'],
            'industry_slug' => ['required', 'exists:industry_profiles,slug'],
            'plan_slug' => ['required', 'exists:subscription_plans,slug'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
        ]);

        $tenant = $tenants->registerTenant($data);
        $user = $tenant->users()->first();
        event(new Registered($user));
        Auth::login($user);

        return redirect()->route('verification.notice')
            ->with('status', 'Your workspace was created and your trial has started. Please verify your email.');
    }
}
