@extends('layouts.app', ['title' => 'Leave'])
@section('content')
<h1 class="text-2xl font-bold">Leave</h1>
<p class="mt-1 text-sm text-slate-500">Leave types, balances, requests and approvals.</p>
<div class="mt-4"><livewire:tenant.leave-manager /></div>
@endsection
