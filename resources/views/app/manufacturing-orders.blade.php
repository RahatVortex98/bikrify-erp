@extends('layouts.app', ['title' => 'Production Orders'])
@section('content')
<h1 class="text-2xl font-bold">Production Orders</h1>
<p class="mt-1 text-sm text-slate-500">Release, issue materials, execute production and receive finished goods through the immutable stock ledger.</p>
<div class="mt-4"><livewire:tenant.order-manager /></div>
@endsection
