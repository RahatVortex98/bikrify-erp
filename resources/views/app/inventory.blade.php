@extends('layouts.app', ['title' => 'Inventory'])
@section('content')
<h1 class="text-2xl font-bold">Inventory</h1>
<p class="mt-1 text-sm text-slate-500">Branch-level stock balances, valuation, low-stock alerts and the full movement ledger. Only branches you are assigned to are shown.</p>
<div class="mt-4"><livewire:tenant.stock-dashboard /></div>
@endsection
