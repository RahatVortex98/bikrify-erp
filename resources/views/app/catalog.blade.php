@extends('layouts.app', ['title' => 'Catalog Settings'])
@section('content')
<h1 class="text-2xl font-bold">Catalog settings</h1>
<p class="mt-1 text-sm text-slate-500">Categories and subcategories, brands, and units of measurement with conversions.</p>
<div class="mt-4"><livewire:tenant.catalog-manager /></div>
@endsection
