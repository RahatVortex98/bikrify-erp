<?php

namespace App\Http\Controllers;

use App\Services\EntitlementService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TenantDashboardController extends Controller
{
    public function index(Request $request, EntitlementService $entitlements)
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);

        $today = now()->toDateString();
        $monthStart = now()->startOfMonth();

        $salesToday = DB::table('sales')->where('tenant_id', $tenant->id)->whereDate('sold_at', $today)->sum('total');
        $salesMonth = DB::table('sales')->where('tenant_id', $tenant->id)->where('sold_at', '>=', $monthStart)->sum('total');
        $dues = DB::table('sales')->where('tenant_id', $tenant->id)->sum('due');

        return view('app.dashboard', [
            'tenant' => $tenant,
            'subscription' => $entitlements->currentSubscription($tenant),
            'plan' => $entitlements->currentPlan($tenant),
            'modules' => $entitlements->visibleModules($tenant),
            'kpis' => [
                'sales_today' => (float) $salesToday,
                'sales_month' => (float) $salesMonth,
                'customer_dues' => (float) $dues,
                'products' => DB::table('products')->where('tenant_id', $tenant->id)->count(),
                'customers' => DB::table('customers')->where('tenant_id', $tenant->id)->count(),
                'suppliers' => DB::table('suppliers')->where('tenant_id', $tenant->id)->count(),
                'branches' => $tenant->branches()->count(),
                'users' => $tenant->users()->count(),
            ],
            'recentSales' => DB::table('sales')->where('tenant_id', $tenant->id)->orderByDesc('sold_at')->limit(8)->get(),
        ]);
    }
}
