@extends('layouts.app', ['title' => 'Billing History', 'tenant' => $tenant, 'modules' => $modules, 'plan' => $plan])
@section('content')
<h1 class="text-2xl font-bold">Billing history</h1>
<p class="mt-1 text-sm text-slate-500">Current: {{ $plan->name ?? '—' }} · {{ $subscription->status ?? '—' }}@if($subscription?->ends_at) · ends {{ $subscription->ends_at->format('d M Y') }}@endif</p>
<div class="mt-4 flex gap-2"><a href="{{ route('app.billing.change-plan') }}" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Upgrade / downgrade package</a><a href="{{ route('billing.notice') }}" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Submit a payment</a></div>

<h2 class="mt-8 font-semibold">Payments</h2>
<div class="mt-2 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="px-4 py-3">Date</th><th>Plan</th><th>Method</th><th>Amount</th><th>Reference</th><th>Status</th></tr></thead><tbody>
@foreach($payments as $p)<tr class="border-t"><td class="px-4 py-3">{{ $p->created_at->format('d M Y') }}</td><td>{{ $p->plan->name }}</td><td>{{ $p->method }}</td><td>৳{{ number_format($p->amount, 2) }}</td><td>{{ $p->transaction_reference }}</td><td>{{ $p->status }}</td></tr>@endforeach
@if($payments->isEmpty())<tr><td colspan="6" class="px-4 py-6 text-slate-500">No payments yet.</td></tr>@endif
</tbody></table></div>
<div class="mt-2">{{ $payments->links() }}</div>

<h2 class="mt-8 font-semibold">Subscription history</h2>
<div class="mt-2 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="px-4 py-3">Date</th><th>Change</th><th>Note</th></tr></thead><tbody>
@foreach($histories as $h)<tr class="border-t"><td class="px-4 py-3">{{ $h->created_at->format('d M Y H:i') }}</td><td>{{ $h->from_status ?? '—' }} → {{ $h->to_status }}</td><td>{{ $h->note }}</td></tr>@endforeach
@if($histories->isEmpty())<tr><td colspan="3" class="px-4 py-6 text-slate-500">No history yet.</td></tr>@endif
</tbody></table></div>
<div class="mt-2">{{ $histories->links() }}</div>

<h2 class="mt-8 font-semibold">Plan change requests</h2>
<ul class="mt-2 space-y-2 text-sm">@foreach($changeRequests as $r)<li class="flex justify-between rounded-xl border border-slate-200 bg-white px-4 py-3"><span>{{ $r->fromPlan->name ?? '—' }} → {{ $r->toPlan->name }} ({{ $r->billing_cycle }}) — {{ $r->status }}</span>@if($r->status==='pending')<form method="POST" action="{{ route('app.billing.change-plan.cancel') }}">@csrf<input type="hidden" name="request_id" value="{{ $r->id }}"><button class="underline">Cancel</button></form>@endif</li>@endforeach @if($changeRequests->isEmpty())<li class="text-slate-500">No plan change requests.</li>@endif</ul>
<div class="mt-2">{{ $changeRequests->links() }}</div>
@endsection
