@extends('layouts.app', ['title' => 'Stock Operations'])
@section('content')
<h1 class="text-2xl font-bold">Stock operations</h1>
<p class="mt-1 text-sm text-slate-500">Stock in, stock out and opening stock. Outbound stock uses FEFO for batch-tracked products unless you choose a batch.</p>
<div class="mt-4"><livewire:tenant.stock-operations /></div>
@endsection
