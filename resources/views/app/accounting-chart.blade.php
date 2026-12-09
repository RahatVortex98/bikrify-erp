@extends('layouts.app', ['title' => 'Chart of Accounts'])
@section('content')
<h1 class="text-2xl font-bold">Chart of Accounts</h1>
<p class="mt-1 text-sm text-slate-500">Configurable accounts and the mappings automatic postings use. System accounts are protected from deletion.</p>
<div class="mt-4"><livewire:tenant.chart-of-accounts-manager /></div>
@endsection
