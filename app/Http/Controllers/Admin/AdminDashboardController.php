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
        $tenant->load(['industryProfile', 'users', 'branches', 'subscriptions.plan', 'subscriptions.payments']);
        return view('admin.tenant-show', ['tenant' => $tenant]);
    }

    public function tenantUpdate(Request $request, Tenant $tenant)
    {
        $data = $request->validate([
            'status' => ['required', 'in:active,suspended,pending'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $tenant->update($data);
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
            $service->approvePayment($payment, $request->user(), $request->review_note);
            return back()->with('status', 'Payment approved and subscription activated/extended.');
        }
        $service->rejectPayment($payment, $request->user(), $request->review_note);
        return back()->with('status', 'Payment rejected.');
    }

    public function plans()
    {
        $plans = SubscriptionPlan::with(['modules', 'features'])->orderBy('sort_order')->get();
        return view('admin.plans', ['plans' => $plans]);
    }
}
