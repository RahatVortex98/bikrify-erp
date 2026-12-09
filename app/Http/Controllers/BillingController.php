<?php

namespace App\Http\Controllers;

use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;

final class BillingController extends Controller
{
    public function notice()
    {
        $tenant = TenantContext::get();
        return view('app.billing-notice', [
            'tenant' => $tenant,
            'plans' => SubscriptionPlan::where('is_active', true)->where('is_archived', false)->orderBy('sort_order')->get(),
        ]);
    }

    public function submitPayment(Request $request)
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);

        $data = $request->validate([
            'plan_id' => ['required', 'exists:subscription_plans,id'],
            'method' => ['required', 'in:bkash,nagad,bank,cash,other'],
            'amount' => ['required', 'numeric', 'min:1'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            'sender_number' => ['nullable', 'string', 'max:30'],
        ]);

        SubscriptionPayment::create(array_merge($data, [
            'tenant_id' => $tenant->id,
            'status' => SubscriptionPayment::STATUS_PENDING,
            'submitted_by' => $request->user()->id,
        ]));

        return back()->with('status', 'Payment submitted. Bikrify will verify it and activate your subscription. You will be notified once reviewed.');
    }
}
