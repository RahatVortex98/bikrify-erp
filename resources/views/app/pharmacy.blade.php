@extends('layouts.app', ['title' => 'Pharmacy'])
@section('content')
<h1 class="text-2xl font-bold">Pharmacy</h1>
<p class="mt-1 text-sm text-slate-500">Medicines, batches, prescriptions, dispensing and recalls. Expired, quarantined and recalled stock can never be sold.</p>
<div class="mt-4"><livewire:tenant.pharmacy-dashboard /></div>
@endsection
