@extends('layouts.app', ['title' => 'Stock Transfers'])
@section('content')
<h1 class="text-2xl font-bold">Stock transfers</h1>
<p class="mt-1 text-sm text-slate-500">Move stock between branches and warehouses with approval, reservation and a complete ledger trail.</p>
<div class="mt-4"><livewire:tenant.transfer-manager /></div>
@endsection
