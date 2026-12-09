@extends('layouts.app', ['title' => 'Cash Registers'])
@section('content')
<h1 class="text-2xl font-bold">Cash Registers</h1>
<p class="mt-1 text-sm text-slate-500">Cashier register sessions: opening cash, deposits, withdrawals, expenses, expected closing balance and counted differences.</p>
<div class="mt-4"><livewire:tenant.register-manager /></div>
@endsection
