@extends('layouts.app', ['title' => 'Customers'])
@section('content')
<h1 class="text-2xl font-bold">Customers</h1>
<p class="mt-1 text-sm text-slate-500">Customer master data, credit limits, dues ledger, store credit and customer-specific prices.</p>
<div class="mt-4"><livewire:tenant.customer-manager /></div>
@endsection
