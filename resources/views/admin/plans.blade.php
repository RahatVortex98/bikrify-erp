@extends('layouts.admin', ['title' => 'Packages'])
@section('content')
<h1 class="text-2xl font-bold">Packages</h1>
<p class="mt-1 text-sm text-slate-500">Package editing UI is Phase 2. The four seeded packages below are the live catalogue used at registration; edit them via Super Admin data tools until the editor lands.</p>
<div class="mt-6 grid gap-4 md:grid-cols-2">
@foreach($plans as $plan)
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-bold">{{ $plan->name }}</h2>
<p class="text-sm text-slate-500">৳{{ number_format($plan->monthly_price) }}/mo · ৳{{ number_format($plan->yearly_price) }}/yr · {{ $plan->trial_days }}-day trial · grace {{ $plan->grace_period_days }}d</p>
<p class="mt-2 text-sm">Limits: {{ $plan->user_limit }} users · {{ $plan->branch_limit }} branches · {{ number_format($plan->product_limit) }} products · {{ number_format($plan->storage_limit_mb) }} MB</p>
<p class="mt-2 text-sm"><span class="font-medium">Modules:</span> {{ $plan->modules->pluck('name')->join(', ') }}</p>
<p class="mt-1 text-sm"><span class="font-medium">Features:</span> {{ $plan->features->pluck('key')->join(', ') }}</p>
</div>
@endforeach
</div>
@endsection
