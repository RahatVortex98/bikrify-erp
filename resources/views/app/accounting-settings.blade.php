@extends('layouts.app', ['title' => 'Accounting Settings'])
@section('content')
<h1 class="text-2xl font-bold">Accounting Settings</h1>
<p class="mt-1 text-sm text-slate-500">Fiscal years, locked periods, account mappings and configurable tax rates. Default currency BDT, timezone Asia/Dhaka.</p>
<div class="mt-4"><livewire:tenant.accounting-settings-manager /></div>
@endsection
