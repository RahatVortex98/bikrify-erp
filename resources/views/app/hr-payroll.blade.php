@extends('layouts.app', ['title' => 'Payroll'])
@section('content')
<h1 class="text-2xl font-bold">Payroll</h1>
<p class="mt-1 text-sm text-slate-500">Snapshotted monthly runs. Draft &rarr; approved (journals post) &rarr; paid. Approved and paid runs are immutable; corrections use supplementary runs.</p>
<div class="mt-4"><livewire:tenant.payroll-manager /></div>
@endsection
