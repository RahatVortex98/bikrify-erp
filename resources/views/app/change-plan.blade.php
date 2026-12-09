@extends('layouts.app', ['title' => 'Change Package', 'tenant' => $tenant, 'modules' => $modules, 'plan' => $plan])
@section('content')
<h1 class="text-2xl font-bold">Upgrade / downgrade package</h1>
<p class="mt-1 text-sm text-slate-500">Current: {{ $plan->name ?? '—' }} ({{ $subscription->status ?? '—' }}). A change takes effect only after Bikrify verifies your payment. Downgrades are blocked if your current users, branches or products exceed the new package's limits.</p>
@if($pendingRequest)<div class="mt-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900">A request to {{ $pendingRequest->toPlan->name }} is already pending review. Cancel it from Billing history before requesting another change.</div>@endif
<form method="POST" action="{{ route('app.billing.change-plan.store') }}" class="mt-6 max-w-lg space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">@csrf
<div><label class="text-sm font-medium">New package</label><select required name="plan_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">@foreach($plans as $p)<option value="{{ $p->id }}">{{ $p->name }} — ৳{{ number_format($p->monthly_price) }}/mo · ৳{{ number_format($p->yearly_price) }}/yr ({{ $p->user_limit }} users, {{ $p->branch_limit }} branches, {{ number_format($p->product_limit) }} products)</option>@endforeach</select></div>
<div><label class="text-sm font-medium">Billing cycle</label><select name="billing_cycle" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></div>
<div><label class="text-sm font-medium">Payment method</label><select required name="method" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="bank">Bank transfer</option><option value="cash">Cash</option><option value="other">Other</option></select></div>
<div><label class="text-sm font-medium">Amount (BDT)</label><input required type="number" step="0.01" min="1" name="amount" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Transaction reference</label><input name="transaction_reference" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Sender number / account</label><input name="sender_number" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Note (optional)</label><textarea name="request_note" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
<button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white" @disabled($pendingRequest)>Request plan change</button>
</form>
@endsection
