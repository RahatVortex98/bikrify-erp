<?php

namespace App\Http\Controllers;

use App\Models\IndustryProfile;
use App\Models\SubscriptionPlan;
use Illuminate\Http\Request;

final class PublicSiteController extends Controller
{
    public function home()
    {
        return view('public.home', [
            'plans' => SubscriptionPlan::where('is_active', true)->where('is_archived', false)->orderBy('sort_order')->get(),
            'profiles' => IndustryProfile::where('is_active', true)->orderBy('sort_order')->get(),
        ]);
    }

    public function page(string $page)
    {
        $allowed = ['features', 'industries', 'solutions', 'pricing', 'about', 'contact', 'privacy', 'terms'];
        abort_unless(in_array($page, $allowed, true), 404);
        return view("public.{$page}", [
            'plans' => SubscriptionPlan::where('is_active', true)->where('is_archived', false)->orderBy('sort_order')->get(),
            'profiles' => IndustryProfile::where('is_active', true)->orderBy('sort_order')->get(),
        ]);
    }

    public function demo(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'business_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);
        \App\Models\DemoRequest::create($data);
        return back()->with('status', 'Thank you. Your demo request has been received and Bikrify will contact you.');
    }
}
