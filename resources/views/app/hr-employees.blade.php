@extends('layouts.app', ['title' => 'Employees'])
@section('content')
<h1 class="text-2xl font-bold">Employees</h1>
<p class="mt-1 text-sm text-slate-500">Employee records, departments, designations, salary structures and private documents.</p>
<div class="mt-4"><livewire:tenant.employee-manager /></div>
@endsection
