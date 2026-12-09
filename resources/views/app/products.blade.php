@extends('layouts.app', ['title' => 'Products'])
@section('content')
<h1 class="text-2xl font-bold">Products</h1>
<p class="mt-1 text-sm text-slate-500">Catalog, variants, bundles, tiered pricing and images — scoped to your business only.</p>
<div class="mt-4"><livewire:tenant.product-manager /></div>
@endsection
