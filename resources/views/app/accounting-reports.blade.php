@extends('layouts.app', ['title' => 'Financial Reports'])
@section('content')
<h1 class="text-2xl font-bold">Financial Reports</h1>
<p class="mt-1 text-sm text-slate-500">Trial balance, profit &amp; loss, balance sheet, cash flow, aging, cash/bank books and branch reports.</p>
<div class="mt-4"><livewire:tenant.financial-reports-manager /></div>
@endsection
