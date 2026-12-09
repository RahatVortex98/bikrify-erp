@extends('layouts.app', ['title' => 'Dashboard', 'tenant' => $tenant, 'modules' => $modules, 'plan' => $plan])
@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ $tenant->name }}</h1>
    <p class="text-sm text-slate-500">{{ $tenant->industryProfile->name ?? '' }} · {{ $tenant->city ?? '' }} · Subscription: {{ $subscription->status ?? 'none' }}@if($subscription?->ends_at) · ends {{ $subscription->ends_at->format('d M Y') }}@endif</p>
</div>
<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
    @foreach([['Today’s sales', '৳'.number_format($kpis['sales_today'], 2)], ['This month’s sales', '৳'.number_format($kpis['sales_month'], 2)], ['Customer dues', '৳'.number_format($kpis['customer_dues'], 2)], ['Products', number_format($kpis['products'])], ['Customers', number_format($kpis['customers'])], ['Suppliers', number_format($kpis['suppliers'])], ['Branches', number_format($kpis['branches'])], ['Users', number_format($kpis['users'])] ] as [$label, $value])
    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">{{ $label }}</p><p class="mt-1 text-2xl font-bold">{{ $value }}</p></div>
    @endforeach
</div>
<div class="mt-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
    <h2 class="font-semibold">Recent sales</h2>
    @if($recentSales->isEmpty())
        <p class="mt-2 text-sm text-slate-500">No sales yet. Sales, POS and inventory workflows arrive in Phase 3 — figures here will be real tenant data, never demo figures.</p>
    @else
        <table class="mt-3 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-2">Invoice</th><th>Total</th><th>Due</th><th>Date</th></tr></thead><tbody>
        @foreach($recentSales as $sale)<tr class="border-t"><td class="py-2">{{ $sale->invoice_no }}</td><td>৳{{ number_format($sale->total, 2) }}</td><td>৳{{ number_format($sale->due, 2) }}</td><td>{{ $sale->sold_at }}</td></tr>@endforeach
        </tbody></table>
    @endif
</div>
<div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">
    <p class="font-semibold">Phase 1 foundation</p>
    <p>Your workspace, subscription and entitlements are live. Product, POS, inventory, purchase, accounting, HR, pharmacy and manufacturing modules are built in Phases 3–8 and will appear here only when they are implemented and entitled.</p>
</div>
@endsection
