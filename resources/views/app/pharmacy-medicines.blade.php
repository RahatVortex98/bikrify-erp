@extends('layouts.app', ['title' => 'Medicine Catalog'])
@section('content')
<h1 class="text-2xl font-bold">Medicine Catalog</h1>
<p class="mt-1 text-sm text-slate-500">Medicine metadata on the existing product catalog: generic name, strength, dosage form, manufacturer, prescription flag, pack size and storage.</p>
<div class="mt-4"><livewire:tenant.medicine-manager /></div>
@endsection
