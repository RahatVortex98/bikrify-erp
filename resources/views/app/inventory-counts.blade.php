@extends('layouts.app', ['title' => 'Stock Counts'])
@section('content')
<h1 class="text-2xl font-bold">Stock counts</h1>
<p class="mt-1 text-sm text-slate-500">Physical counts reconciled against system quantities. Variances post as new movements.</p>
<div class="mt-4"><livewire:tenant.count-manager /></div>
@endsection
