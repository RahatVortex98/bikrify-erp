@extends('layouts.app', ['title' => 'Purchases'])
@section('content')
<h1 class="text-2xl font-bold">Purchases</h1>
<p class="mt-1 text-sm text-slate-500">Purchase orders, goods receipt into the inventory ledger, returns to suppliers and supplier payments. Only branches you are assigned to are shown.</p>
<div class="mt-4"><livewire:tenant.purchase-manager /></div>
@endsection
