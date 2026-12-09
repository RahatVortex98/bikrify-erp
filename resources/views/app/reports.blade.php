@extends('layouts.app', ['title' => 'Sales Reports'])
@section('content')
<h1 class="text-2xl font-bold">Sales Reports</h1>
<p class="mt-1 text-sm text-slate-500">Daily and monthly sales, breakdowns by product, category, customer, cashier and branch, payment methods, discounts, tax, returns and outstanding dues.</p>
<div class="mt-4"><livewire:tenant.reports-manager /></div>
@endsection
