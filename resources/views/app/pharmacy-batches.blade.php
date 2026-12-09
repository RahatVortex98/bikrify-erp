@extends('layouts.app', ['title' => 'Batch Management'])
@section('content')
<h1 class="text-2xl font-bold">Batch Management</h1>
<p class="mt-1 text-sm text-slate-500">Batch status, quarantine and release, and full traceability from the stock ledger.</p>
<div class="mt-4"><livewire:tenant.batch-manager /></div>
@endsection
