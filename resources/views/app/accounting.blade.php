@extends('layouts.app', ['title' => 'Accounting'])
@section('content')
<h1 class="text-2xl font-bold">Accounting Dashboard</h1>
<p class="mt-1 text-sm text-slate-500">Real balances from posted journal entries. Draft journals never affect these figures.</p>
<div class="mt-4"><livewire:tenant.accounting-dashboard /></div>
@endsection
