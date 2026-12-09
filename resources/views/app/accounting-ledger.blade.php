@extends('layouts.app', ['title' => 'General Ledger'])
@section('content')
<h1 class="text-2xl font-bold">General Ledger</h1>
<p class="mt-1 text-sm text-slate-500">Opening, movements and running balance per account, from posted entries only.</p>
<div class="mt-4"><livewire:tenant.ledger-manager /></div>
@endsection
