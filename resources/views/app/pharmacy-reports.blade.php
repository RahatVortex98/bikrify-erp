@extends('layouts.app', ['title' => 'Pharmacy Reports'])
@section('content')
<h1 class="text-2xl font-bold">Pharmacy Reports</h1>
<p class="mt-1 text-sm text-slate-500">Batch stock, expiry, sales by medicine and generic, dispensing, purchases and quarantine history.</p>
<div class="mt-4"><livewire:tenant.pharmacy-reports-manager /></div>
@endsection
