@extends('layouts.app', ['title' => 'Manufacturing'])
@section('content')
<h1 class="text-2xl font-bold">Manufacturing</h1>
<p class="mt-1 text-sm text-slate-500">Production planning, orders, costing and quality. Plans never reserve stock; only released orders consume materials through the stock ledger.</p>
<div class="mt-4"><livewire:tenant.manufacturing-dashboard /></div>
@endsection
