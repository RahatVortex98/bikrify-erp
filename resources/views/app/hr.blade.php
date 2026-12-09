@extends('layouts.app', ['title' => 'HR & Payroll'])
@section('content')
<h1 class="text-2xl font-bold">HR &amp; Payroll</h1>
<p class="mt-1 text-sm text-slate-500">Employees, attendance, leave, salary advances and payroll. Salary data is restricted to managers and payroll staff; employees see only their own payslips.</p>
<div class="mt-4"><livewire:tenant.hr-dashboard /></div>
@endsection
