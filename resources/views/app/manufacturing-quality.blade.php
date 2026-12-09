@extends('layouts.app', ['title' => 'Quality & Rework'])
@section('content')
<h1 class="text-2xl font-bold">Quality & Rework</h1>
<p class="mt-1 text-sm text-slate-500">Inspection templates, QC records, rework orders and scrap. Failed inspections quarantine finished-goods batches.</p>
<div class="mt-4"><livewire:tenant.quality-manager /></div>
@endsection
