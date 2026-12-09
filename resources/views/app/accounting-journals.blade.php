@extends('layouts.app', ['title' => 'Journal Entries'])
@section('content')
<h1 class="text-2xl font-bold">Journal Entries</h1>
<p class="mt-1 text-sm text-slate-500">Manual journals, posting and reversals. Posted entries are immutable.</p>
<div class="mt-4"><livewire:tenant.journal-manager /></div>
@endsection
