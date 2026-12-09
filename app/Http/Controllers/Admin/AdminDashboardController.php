<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Services\SubscriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Platform Super Admin. All figures are real database values — no demo data.
 * Tenant-scoped models are queried with the scope explicitly removed here
 * because this controller is platform-level and guarded by EnsurePlatformAdmin.
 */
final class AdminDashboardController extends Controller
{
    public function dashboard()
    {
        $now = now();
        return view('admin.dashboard', [
            'totalBusinesses' => Tenant::count(),
            'activeTenants' => Tenant::where('status', 'active')->count(),
            'suspendedTenants' => Tenant::where('status', 'suspended')->count(),
            'trialTenants' => Subscription::where('status', Subscription::STATUS_TRIAL)->distinct('tenant_id')->count('tenant_id'),
            'activeSubscriptions' => Subscription::where('status', Subscription::STATUS_ACTIVE)->count(),
            'expiredSubscriptions' => Subscription::where('status', Subscription::STATUS_EXPIRED)->count(),
            'pendingPayments' => SubscriptionPayment::where('status', SubscriptionPayment::STATUS_PENDING)->count(),
            'paymentsCollected' => (float) SubscriptionPayment::where('status', SubscriptionPayment::STATUS_APPROVED)->sum('amount'),
            'mrr' => (float) Subscription::where('status', Subscription::STATUS_ACTIVE)->where('billing_cycle', 'monthly')
                ->join('subscription_plans', 'subscriptions.plan_id', '=', 'subscription_plans.id')->sum('subscription_plans.monthly_price'),
            'newThisMonth' => Tenant::where('created_at', '>=', $now->copy()->startOfMonth())->count(),
            'expiringSoon' => Subscription::whereIn('status', [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIAL])
                ->where('ends_at', '<=', $now->copy()->addDays(14))->where('ends_at', '>=', $now)->count(),
            'packageDistribution' => SubscriptionPlan::withCount(['subscriptions' => fn ($q) => $q->whereIn('status', [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIAL])])->orderBy('sort_order')->get(),
            'industryDistribution' => DB::table('tenants')->join('industry_profiles', 'tenants.industry_profile_id', '=', 'industry_profiles.id')->select('industry_profiles.name', DB::raw('count(*) as total'))->groupBy('industry_profiles.name')->orderByDesc('total')->get(),
            'recentTenants' => Tenant::with(['industryProfile', 'subscriptions.plan'])->latest()->limit(8)->get(),
            'recentPayments' => SubscriptionPayment::with(['tenant', 'plan'])->latest()->limit(8)->get(),
            'expiring' => Subscription::with(['tenant', 'plan'])->whereIn('status', [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIAL])->where('ends_at', '<=', $now->copy()->addDays(14))->orderBy('ends_at')->limit(8)->get(),
        ]);
    }

    public function tenants(Request $request)
    {
        $tenants = Tenant::with(['industryProfile', 'subscriptions.plan'])
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$request->q.'%')->orWhere('email', 'like', '%'.$request->q.'%')))
            ->when($request->filled('industry'), fn ($q) => $q->where('industry_profile_id', $request->industry))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest()->paginate(20)->withQueryString();
        return view('admin.tenants', [
            'tenants' => $tenants,
            'profiles' => \App\Models\IndustryProfile::orderBy('sort_order')->get(),
        ]);
    }

    public function tenantShow(Tenant $tenant)
    {
        $tenant->load(['industryProfile', 'users', 'branches', 'subscriptions.plan', 'subscriptions.payments', 'customAgreements']);
        return view('admin.tenant-show', [
            'tenant' => $tenant,
            'plans' => SubscriptionPlan::where('is_active', true)->where('is_archived', false)->orderBy('sort_order')->get(),
        ]);
    }

    public function tenantUpdate(Request $request, Tenant $tenant)
    {
        $data = $request->validate([
            'status' => ['required', 'in:active,suspended,pending'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $before = $tenant->only(['status', 'notes']);
        $tenant->update($data);
        \App\Services\AuditService::log('tenant.status_changed', $tenant->id, $request->user(), Tenant::class, $tenant->id, $before, $data, $request);
        return back()->with('status', 'Business updated.');
    }

    public function payments(Request $request)
    {
        $payments = SubscriptionPayment::with(['tenant', 'plan'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest()->paginate(20)->withQueryString();
        return view('admin.payments', ['payments' => $payments]);
    }

    public function paymentReview(Request $request, SubscriptionPayment $payment, SubscriptionService $service)
    {
        $request->validate(['decision' => ['required', 'in:approved,rejected'], 'review_note' => ['nullable', 'string', 'max:1000']]);
        if ($payment->status !== SubscriptionPayment::STATUS_PENDING) {
            return back()->withErrors(['decision' => 'This payment has already been reviewed.']);
        }
        if ($request->decision === 'approved') {
            // Payments linked to a pending plan-change request apply the
            // change (new plan + term + entitlements) instead of merely
            // extending the current subscription.
            $changeRequest = $payment->changeRequest()->where('status', \App\Models\SubscriptionChangeRequest::STATUS_PENDING)->first();
            if ($changeRequest) {
                try {
                    $service->applyPlanChange($changeRequest, $request->user(), $request->review_note);
                } catch (\InvalidArgumentException $e) {
                    return back()->withErrors(['decision' => $e->getMessage()]);
                }
                \App\Services\AuditService::log('payment.approved', $payment->tenant_id, $request->user(), SubscriptionPayment::class, $payment->id, ['status' => 'pending'], ['status' => 'approved', 'plan_change' => true], $request);
                return back()->with('status', 'Payment approved and plan change applied.');
            }
            $service->approvePayment($payment, $request->user(), $request->review_note);
            \App\Services\AuditService::log('payment.approved', $payment->tenant_id, $request->user(), SubscriptionPayment::class, $payment->id, ['status' => 'pending'], ['status' => 'approved'], $request);
            return back()->with('status', 'Payment approved and subscription activated/extended.');
        }
        $service->rejectPayment($payment, $request->user(), $request->review_note);
        \App\Services\AuditService::log('payment.rejected', $payment->tenant_id, $request->user(), SubscriptionPayment::class, $payment->id, ['status' => 'pending'], ['status' => 'rejected'], $request);
        return back()->with('status', 'Payment rejected.');
    }

    /** @deprecated Package editing moved to PackageManager (admin.packages). */
    public function plans()
    {
        return redirect()->route('admin.packages');
    }
}
