@extends('layouts.app', ['title' => 'Batch Recalls'])
@section('content')
<h1 class="text-2xl font-bold">Batch Recalls</h1>
<p class="mt-1 text-sm text-slate-500">Recall lifecycle: draft, submitted, approved, active, completed. Activation blocks matching batches everywhere.</p>
<div class="mt-4"><livewire:tenant.recall-manager /></div>
@endsection
