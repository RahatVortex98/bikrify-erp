@extends('layouts.app', ['title' => 'Manufacturing Reports'])
@section('content')
<h1 class="text-2xl font-bold">Manufacturing Reports</h1>
<p class="mt-1 text-sm text-slate-500">BOM, plan, order, consumption, shortage, production, cost, variance, scrap, QC, rework and branch reports.</p>
<div class="mt-4"><livewire:tenant.manufacturing-reports-manager /></div>
@endsection
