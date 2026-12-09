@extends('layouts.admin', ['title' => 'Super Admin Dashboard'])
@section('content')
<h1 class="text-2xl font-bold">Platform overview</h1>
<p class="mt-1 text-sm text-slate-500">All figures below are live database values.</p>
<div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
@foreach([['Total businesses', $totalBusinesses], ['Active tenants', $activeTenants], ['Suspended tenants', $suspendedTenants], ['Trial tenants', $trialTenants], ['Active subscriptions', $activeSubscriptions], ['Expired subscriptions', $expiredSubscriptions], ['Pending payments', $pendingPayments], ['Payments collected (approved)', '৳'.number_format($paymentsCollected, 2)], ['Monthly recurring revenue', '৳'.number_format($mrr, 2)], ['New this month', $newThisMonth], ['Expiring in 14 days', $expiringSoon]] as [$label, $value])
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">{{ $label }}</p><p class="mt-1 text-2xl font-bold">{{ $value }}</p></div>
@endforeach
</div>
<div class="mt-6 grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Package distribution</h2><ul class="mt-3 space-y-1 text-sm">@foreach($packageDistribution as $p)<li class="flex justify-between"><span>{{ $p->name }}</span><span class="font-semibold">{{ $p->subscriptions_count }} active/trial</span></li>@endforeach</ul></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Industry distribution</h2><ul class="mt-3 space-y-1 text-sm">@foreach($industryDistribution as $row)<li class="flex justify-between"><span>{{ $row->name }}</span><span class="font-semibold">{{ $row->total }}</span></li>@endforeach @if($industryDistribution->isEmpty())<li class="text-slate-500">No businesses yet.</li>@endif</ul></div>
</div>
<div class="mt-6 grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Recent businesses</h2><ul class="mt-3 space-y-2 text-sm">@foreach($recentTenants as $t)<li class="flex justify-between"><span>{{ $t->name }} <span class="text-slate-400">({{ $t->industryProfile->name ?? '—' }})</span></span><span class="text-slate-500">{{ $t->created_at->format('d M Y') }}</span></li>@endforeach @if($recentTenants->isEmpty())<li class="text-slate-500">None yet.</li>@endif</ul></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Recent payments</h2><ul class="mt-3 space-y-2 text-sm">@foreach($recentPayments as $p)<li class="flex justify-between"><span>{{ $p->tenant->name }} — {{ $p->method }}</span><span class="font-semibold">৳{{ number_format($p->amount, 2) }} ({{ $p->status }})</span></li>@endforeach @if($recentPayments->isEmpty())<li class="text-slate-500">None yet.</li>@endif</ul></div>
</div>
<div class="mt-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Expiring subscriptions</h2><ul class="mt-3 space-y-2 text-sm">@foreach($expiring as $s)<li class="flex justify-between"><span>{{ $s->tenant->name }} — {{ $s->plan->name }}</span><span>ends {{ $s->ends_at?->format('d M Y') }}</span></li>@endforeach @if($expiring->isEmpty())<li class="text-slate-500">None expiring in the next 14 days.</li>@endif</ul></div>
@endsection
