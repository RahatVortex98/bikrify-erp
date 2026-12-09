@extends('layouts.app', ['title' => 'Production Plans'])
@section('content')
<h1 class="text-2xl font-bold">Production Plans</h1>
<p class="mt-1 text-sm text-slate-500">Plan finished-goods production and check material requirements before releasing anything to the floor.</p>
<div class="mt-4"><livewire:tenant.plan-manager /></div>
@endsection
