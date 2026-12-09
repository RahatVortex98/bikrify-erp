@extends('layouts.public')
@section('content')
<div class="mx-auto max-w-2xl px-4 py-12 sm:px-6">
<h1 class="text-2xl font-bold text-[#0F1E3A]">Create your workspace</h1>
<p class="mt-2 text-sm text-slate-500">Register with your business email and create your own password. We never ask for your email account password.</p>
@if($errors->any())<div class="mt-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
<form method="POST" action="{{ route('register') }}" class="mt-6 grid gap-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm sm:grid-cols-2">@csrf
<div><label class="text-sm font-medium">Your name</label><input required name="name" value="{{ old('name') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Business email</label><input required type="email" name="email" value="{{ old('email') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Password</label><input required type="password" name="password" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Confirm password</label><input required type="password" name="password_confirmation" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div class="sm:col-span-2"><label class="text-sm font-medium">Business name</label><input required name="business_name" value="{{ old('business_name') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Industry</label><select required name="industry_slug" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select industry</option>@foreach($profiles as $p)<option value="{{ $p->slug }}" @selected(old('industry_slug', $selectedIndustry) === $p->slug)>{{ $p->name }}</option>@endforeach</select></div>
<div><label class="text-sm font-medium">Package</label><select required name="plan_slug" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select package</option>@foreach($plans as $p)<option value="{{ $p->slug }}" @selected(old('plan_slug', $selectedPlan) === $p->slug)>{{ $p->name }} — ৳{{ number_format($p->monthly_price) }}/mo, {{ $p->trial_days }}-day trial</option>@endforeach</select></div>
<div><label class="text-sm font-medium">Phone</label><input name="phone" value="{{ old('phone') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">City</label><input name="city" value="{{ old('city') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div class="sm:col-span-2"><label class="text-sm font-medium">Address</label><input name="address" value="{{ old('address') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white sm:col-span-2">Create workspace &amp; start trial</button>
</form>
</div>
@endsection
