@extends('layouts.app', ['title' => 'Sales'])
@section('content')
<h1 class="text-2xl font-bold">Sales</h1>
<p class="mt-1 text-sm text-slate-500">Invoices, payments, cancellations and returns. Completed invoices are never edited or deleted — corrections go through cancellations and returns.</p>
<div class="mt-4"><livewire:tenant.sales-manager /></div>
@endsection
