<?php

namespace App\Http\Controllers;

use App\Models\SubscriptionHistory;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\AuditService;
use App\Services\EntitlementService;
use App\Services\SubscriptionService;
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
        AuditService::log('billing.payment_submitted', $tenant->id, $request->user(), SubscriptionPayment::class, null, null, ['plan_id' => $data['plan_id'], 'amount' => $data['amount'], 'method' => $data['method']], $request);

        return back()->with('status', 'Payment submitted. Bikrify will verify it and activate your subscription. You will be notified once reviewed.');
    }

    /** Tenant's own payment + subscription history — scoped to the context tenant only. */
    public function history(EntitlementService $entitlements)
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);
        return view('app.billing-history', [
            'tenant' => $tenant,
            'modules' => $entitlements->visibleModules($tenant),
            'plan' => $entitlements->currentPlan($tenant),
            'subscription' => $entitlements->currentSubscription($tenant),
            'payments' => SubscriptionPayment::where('tenant_id', $tenant->id)->with('plan')->latest()->paginate(20),
            'histories' => SubscriptionHistory::where('tenant_id', $tenant->id)->with('subscription.plan')->latest()->paginate(20),
            'changeRequests' => \App\Models\SubscriptionChangeRequest::where('tenant_id', $tenant->id)->with(['fromPlan', 'toPlan'])->latest()->paginate(20),
        ]);
    }

    public function changePlanForm(EntitlementService $entitlements)
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);
        abort_unless(auth()->user()->canManageTenant(), 403);
        return view('app.change-plan', [
            'tenant' => $tenant,
            'modules' => $entitlements->visibleModules($tenant),
            'plan' => $entitlements->currentPlan($tenant),
            'subscription' => $entitlements->currentSubscription($tenant),
            'plans' => SubscriptionPlan::where('is_active', true)->where('is_archived', false)->orderBy('sort_order')->get(),
            'pendingRequest' => \App\Models\SubscriptionChangeRequest::where('tenant_id', $tenant->id)->where('status', 'pending')->latest()->first(),
        ]);
    }

    public function storeChangePlan(Request $request, SubscriptionService $service, EntitlementService $entitlements)
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);
        abort_unless(auth()->user()->canManageTenant(), 403);

        $data = $request->validate([
            'plan_id' => ['required', 'exists:subscription_plans,id'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
            'method' => ['required', 'in:bkash,nagad,bank,cash,other'],
            'amount' => ['required', 'numeric', 'min:1'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            'sender_number' => ['nullable', 'string', 'max:30'],
            'request_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $plan = SubscriptionPlan::findOrFail($data['plan_id']);
        [$ok, $message] = $service->canApplyPlan($tenant, $plan);
        if (! $ok) {
            return back()->withErrors(['plan_id' => $message]);
        }
        try {
            $service->requestPlanChange($tenant, $plan, $data['billing_cycle'], $request->user(), $data);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['plan_id' => $e->getMessage()]);
        }
        return redirect()->route('app.billing.history')->with('status', 'Plan change requested. Bikrify will verify your payment, then the new package takes effect.');
    }

    public function cancelChangeRequest(Request $request)
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);
        $data = $request->validate(['request_id' => ['required', 'exists:subscription_change_requests,id']]);
        // Scoped lookup: a foreign tenant's request ID resolves to 404 here.
        $changeRequest = \App\Models\SubscriptionChangeRequest::where('tenant_id', $tenant->id)->findOrFail($data['request_id']);
        if ($changeRequest->status !== 'pending') {
            return back()->withErrors(['request_id' => 'Only a pending request can be cancelled.']);
        }
        $changeRequest->update(['status' => 'cancelled']);
        AuditService::log('subscription.change_cancelled', $tenant->id, $request->user(), \App\Models\SubscriptionChangeRequest::class, $changeRequest->id, ['status' => 'pending'], ['status' => 'cancelled'], $request);
        return back()->with('status', 'Plan change request cancelled.');
    }
}
