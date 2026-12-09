@extends('layouts.app', ['title' => 'Branches & Warehouses', 'tenant' => $tenant, 'modules' => $modules, 'plan' => $plan])
@section('content')
<h1 class="text-2xl font-bold">Branches &amp; warehouses</h1>
<p class="mt-1 text-sm text-slate-500">Branches used: {{ $branches->count() }} of {{ $branchLimit }} allowed by your package.</p>
<div class="mt-6 grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Branches</h2>
<ul class="mt-3 space-y-2 text-sm">@foreach($branches as $b)<li class="border-b border-slate-100 pb-2"><span class="font-medium">{{ $b->name }}</span>@if($b->is_main) (main)@endif — {{ $b->city }} · Warehouses: {{ $b->warehouses->pluck('name')->join(', ') ?: 'None' }}</li>@endforeach</ul>
<form method="POST" action="{{ route('app.settings.branches.store') }}" class="mt-4 space-y-3">@csrf
<input required name="name" placeholder="New branch name" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input name="city" placeholder="City" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input name="phone" placeholder="Phone" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Add branch</button></form>
</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Warehouses</h2>
<form method="POST" action="{{ route('app.settings.warehouses.store') }}" class="mt-3 space-y-3">@csrf
<select required name="branch_id" class="w-full rounded-lg border border-slate-300 px-3 py-2">@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
<input required name="name" placeholder="Warehouse name" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input name="address" placeholder="Address" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Add warehouse</button></form>
</div>
</div>
@endsection
