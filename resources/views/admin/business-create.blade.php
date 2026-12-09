@extends('layouts.admin', ['title' => 'Register Business'])
@section('content')
<h1 class="text-2xl font-bold">Register a business manually</h1>
<p class="mt-1 text-sm text-slate-500">Creates the tenant, owner, main branch/warehouse and trial subscription — the same flow as public registration.</p>
@if($errors->any())<div class="mt-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
<form method="POST" action="{{ route('admin.tenants.store') }}" class="mt-6 grid max-w-2xl gap-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm sm:grid-cols-2">@csrf
<div><label class="text-sm font-medium">Owner name</label><input required name="name" value="{{ old('name') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Business email</label><input required type="email" name="email" value="{{ old('email') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Temporary password</label><input required type="password" name="password" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Phone</label><input name="phone" value="{{ old('phone') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div class="sm:col-span-2"><label class="text-sm font-medium">Business name</label><input required name="business_name" value="{{ old('business_name') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Industry</label><select required name="industry_slug" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">@foreach($profiles as $p)<option value="{{ $p->slug }}">{{ $p->name }}</option>@endforeach</select></div>
<div><label class="text-sm font-medium">Package</label><select required name="plan_slug" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">@foreach($plans as $p)<option value="{{ $p->slug }}">{{ $p->name }}</option>@endforeach</select></div>
<div><label class="text-sm font-medium">City</label><input name="city" value="{{ old('city') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Address</label><input name="address" value="{{ old('address') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white sm:col-span-2">Register business</button>
</form>
@endsection
