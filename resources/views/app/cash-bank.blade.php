@extends('layouts.app', ['title' => 'Cash & Bank'])
@section('content')
<h1 class="text-2xl font-bold">Cash &amp; Bank</h1>
<p class="mt-1 text-sm text-slate-500">Cash and bank accounts, deposits, withdrawals, transfers, vouchers, advances and reconciliation. Manual records only — no bank API integration is claimed.</p>
<div class="mt-4"><livewire:tenant.cash-bank-manager /></div>
@endsection
