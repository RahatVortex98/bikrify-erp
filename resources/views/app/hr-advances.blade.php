@extends('layouts.app', ['title' => 'Salary Advances'])
@section('content')
<h1 class="text-2xl font-bold">Salary Advances</h1>
<p class="mt-1 text-sm text-slate-500">Advances are tracked separately as employee advances and recovered through payroll.</p>
<div class="mt-4"><livewire:tenant.salary-advance-manager /></div>
@endsection
