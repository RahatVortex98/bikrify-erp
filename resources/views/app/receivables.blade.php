@extends('layouts.app', ['title' => 'Customer Receivables'])
@section('content')
<h1 class="text-2xl font-bold">Customer Receivables</h1>
<p class="mt-1 text-sm text-slate-500">Aging, statements and customer advances, reconciled with the General Ledger.</p>
<div class="mt-4"><livewire:tenant.receivables-manager /></div>
@endsection
