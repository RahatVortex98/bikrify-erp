@extends('layouts.app', ['title' => 'Suppliers'])
@section('content')
<h1 class="text-2xl font-bold">Suppliers</h1>
<p class="mt-1 text-sm text-slate-500">Supplier master data, credit terms and the supplier ledger — opening balance, purchases, returns and payments.</p>
<div class="mt-4"><livewire:tenant.supplier-manager /></div>
@endsection
