@extends('layouts.admin', ['title' => 'Business details'])
@section('content')
<h1 class="text-2xl font-bold">{{ $tenant->name }}</h1>
<p class="text-sm text-slate-500">{{ $tenant->email }} · {{ $tenant->phone }} · {{ $tenant->address }}, {{ $tenant->city }}, {{ $tenant->country }} · Industry: {{ $tenant->industryProfile->name ?? '—' }} · Onboarding: {{ $tenant->onboarding_completed_at ? 'Completed' : 'Step '.$tenant->onboarding_step.' of 9' }}</p>
<div class="mt-6 grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Status &amp; notes</h2>
<form method="POST" action="{{ route('admin.tenants.update', $tenant) }}" class="mt-3 space-y-3">@csrf @method('PATCH')
<select name="status" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="active" @selected($tenant->status==='active')>Active</option><option value="suspended" @selected($tenant->status==='suspended')>Suspended</option><option value="pending" @selected($tenant->status==='pending')>Pending</option></select>
<textarea name="notes" rows="4" placeholder="Internal notes" class="w-full rounded-lg border border-slate-300 px-3 py-2">{{ $tenant->notes }}</textarea>
<button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Save</button></form></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Users &amp; branches</h2><ul class="mt-3 space-y-1 text-sm">@foreach($tenant->users as $u)<li>{{ $u->name }} — {{ $u->email }} ({{ $u->role }})</li>@endforeach</ul><ul class="mt-3 space-y-1 text-sm">@foreach($tenant->branches as $b)<li>Branch: {{ $b->name }}@if($b->is_main) (main)@endif</li>@endforeach</ul></div>
</div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Assign package</h2>
<form method="POST" action="{{ route('admin.tenants.assign-plan', $tenant) }}" class="mt-3 flex flex-wrap gap-2">@csrf
<select name="plan_id" class="rounded-lg border border-slate-300 px-3 py-2">@foreach($plans as $p)<option value="{{ $p->id }}">{{ $p->name }} — ৳{{ number_format($p->monthly_price) }}/mo</option>@endforeach</select>
<select name="billing_cycle" class="rounded-lg border border-slate-300 px-3 py-2"><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select>
<input name="note" placeholder="Note (optional)" class="rounded-lg border border-slate-300 px-3 py-2">
<button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Assign &amp; sync entitlements</button></form>
<p class="mt-2 text-xs text-slate-500">Downgrades are blocked when current users, branches or products exceed the new package's limits.</p></div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Subscription history</h2><ul class="mt-3 space-y-1 text-sm">@foreach($tenant->subscriptions as $s)<li>{{ $s->plan->name }} — {{ $s->status }} — {{ $s->starts_at?->format('d M Y') }} to {{ $s->ends_at?->format('d M Y') }}</li>@endforeach @if($tenant->subscriptions->isEmpty())<li class="text-slate-500">No subscriptions.</li>@endif</ul></div>
<div class="mt-4"><livewire:admin.tenant-entitlements :tenantId="$tenant->id" /></div>
@endsection
