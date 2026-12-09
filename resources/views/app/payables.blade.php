@extends('layouts.app', ['title' => 'Supplier Payables'])
@section('content')
<h1 class="text-2xl font-bold">Supplier Payables</h1>
<p class="mt-1 text-sm text-slate-500">Aging, statements and supplier advances, reconciled with the General Ledger.</p>
<div class="mt-4"><livewire:tenant.payables-manager /></div>
@endsection
