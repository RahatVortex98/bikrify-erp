@extends('layouts.app', ['title' => 'Billing & Subscription', 'tenant' => $tenant ?? null, 'modules' => [], 'plan' => null])
@section('content')
<h1 class="text-2xl font-bold">Billing &amp; Subscription</h1>
<p class="mt-2 text-sm text-slate-600">Your subscription is not currently active. Your data is preserved. Choose a package and submit your payment details — Bikrify verifies payments manually (bKash, Nagad, bank transfer or cash).</p>
@if(session('status'))<div class="mt-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>@endif
<form method="POST" action="{{ route('app.billing.payment') }}" class="mt-6 max-w-lg space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">@csrf
<div><label class="text-sm font-medium">Package</label><select required name="plan_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">@foreach($plans as $p)<option value="{{ $p->id }}">{{ $p->name }} — ৳{{ number_format($p->monthly_price) }}/month</option>@endforeach</select></div>
<div><label class="text-sm font-medium">Payment method</label><select required name="method" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="bank">Bank transfer</option><option value="cash">Cash</option><option value="other">Other</option></select></div>
<div><label class="text-sm font-medium">Amount (BDT)</label><input required type="number" step="0.01" min="1" name="amount" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Transaction reference</label><input name="transaction_reference" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Sender number / account</label><input name="sender_number" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Submit payment for verification</button>
</form>
@endsection
