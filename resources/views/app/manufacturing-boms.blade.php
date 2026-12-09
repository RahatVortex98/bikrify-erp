@extends('layouts.app', ['title' => 'Bills of Materials'])
@section('content')
<h1 class="text-2xl font-bold">Bills of Materials</h1>
<p class="mt-1 text-sm text-slate-500">Versioned BOMs with approval, wastage and substitute components. Released orders keep a snapshot of the BOM version they started with.</p>
<div class="mt-4"><livewire:tenant.bom-manager /></div>
@endsection
