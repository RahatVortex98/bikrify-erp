<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DemoRequest;
use App\Models\Subscription;
use App\Models\SubscriptionChangeRequest;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Services\AuditService;
use App\Services\SubscriptionService;
use Illuminate\Http\Request;

final class SubscriptionAdminController extends Controller
{
    public function subscriptions(Request $request)
    {
        $subs = Subscription::with(['tenant', 'plan'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest()->paginate(20)->withQueryString();
        return view('admin.subscriptions', ['subscriptions' => $subs]);
    }

    public function assignPlan(Request $request, Tenant $tenant, SubscriptionService $service)
    {
        $data = $request->validate([
            'plan_id' => ['required', 'exists:subscription_plans,id'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $plan = SubscriptionPlan::findOrFail($data['plan_id']);
        if (! $plan->is_active || $plan->is_archived) {
            return back()->withErrors(['plan_id' => 'The selected package is not active.']);
        }
        try {
            $service->assignPlan($tenant, $plan, $request->user(), $data['note'] ?? null, $data['billing_cycle']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['plan_id' => $e->getMessage()]);
        }
        return back()->with('status', "Package assigned: {$plan->name}. Entitlements synced.");
    }

    public function changeRequests(Request $request)
    {
        $requests = SubscriptionChangeRequest::with(['tenant', 'fromPlan', 'toPlan', 'payment'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest()->paginate(20)->withQueryString();
        return view('admin.change-requests', ['requests' => $requests]);
    }

    public function reviewChangeRequest(Request $request, SubscriptionChangeRequest $changeRequest, SubscriptionService $service)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($changeRequest->status !== SubscriptionChangeRequest::STATUS_PENDING) {
            return back()->withErrors(['decision' => 'This request has already been reviewed.']);
        }
        if ($data['decision'] === 'approved') {
            try {
                $service->applyPlanChange($changeRequest, $request->user(), $data['review_note'] ?? null);
            } catch (\InvalidArgumentException $e) {
                return back()->withErrors(['decision' => $e->getMessage()]);
            }
            return back()->with('status', 'Plan change approved and applied.');
        }
        $changeRequest->update([
            'status' => SubscriptionChangeRequest::STATUS_REJECTED,
            'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null,
        ]);
        if ($changeRequest->payment) {
            $changeRequest->payment->update(['status' => \App\Models\SubscriptionPayment::STATUS_REJECTED, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null]);
        }
        AuditService::log('subscription.change_rejected', $changeRequest->tenant_id, $request->user(), SubscriptionChangeRequest::class, $changeRequest->id, ['status' => 'pending'], ['status' => 'rejected'], $request);
        return back()->with('status', 'Plan change request rejected.');
    }

    public function auditLogs(Request $request)
    {
        $logs = AuditLog::with(['user'])
            ->when($request->filled('tenant_id'), fn ($q) => $q->where('tenant_id', $request->tenant_id))
            ->when($request->filled('action'), fn ($q) => $q->where('action', 'like', '%'.$request->action.'%'))
            ->latest()->paginate(30)->withQueryString();
        return view('admin.audit-logs', ['logs' => $logs, 'tenants' => Tenant::orderBy('name')->get(['id', 'name'])]);
    }

    public function demoRequests(Request $request)
    {
        $demos = DemoRequest::when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest()->paginate(20)->withQueryString();
        return view('admin.demo-requests', ['demos' => $demos]);
    }

    public function demoRequestUpdate(Request $request, DemoRequest $demo)
    {
        $data = $request->validate([
            'status' => ['required', 'in:new,contacted,converted,closed'],
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $before = $demo->only(['status', 'admin_note']);
        $demo->update($data);
        AuditService::log('demo_request.updated', null, $request->user(), DemoRequest::class, $demo->id, $before, $data, $request);
        return back()->with('status', 'Demo request updated.');
    }
}
