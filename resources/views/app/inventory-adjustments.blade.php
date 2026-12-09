@extends('layouts.app', ['title' => 'Stock Adjustments'])
@section('content')
<h1 class="text-2xl font-bold">Stock adjustments</h1>
<p class="mt-1 text-sm text-slate-500">Correct stock with approved, audited adjustments. Adjustments never edit history.</p>
<div class="mt-4"><livewire:tenant.adjustment-manager /></div>
@endsection
