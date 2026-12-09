@extends('layouts.app', ['title' => 'Payslip'])
@section('content')
<div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm max-w-2xl">
<h1 class="text-xl font-bold">{{ $tenant->business_name ?? $tenant->name }} — Payslip</h1>
<p class="text-sm text-slate-500">{{ $item->run->month }} &middot; {{ $item->employee->name }} ({{ $item->employee->employee_code }})</p>
<table class="mt-4 w-full text-sm">
@foreach(($item->snapshot['earnings'] ?? []) as $row)
<tr class="border-b"><td class="py-1">{{ $row['name'] }}</td><td class="py-1 text-right">৳{{ number_format((float) $row['amount'], 2) }}</td></tr>
@endforeach
<tr class="border-b font-semibold"><td class="py-1">Gross pay</td><td class="py-1 text-right">৳{{ number_format((float) $item->gross_pay, 2) }}</td></tr>
@foreach(($item->snapshot['deductions'] ?? []) as $row)
<tr class="border-b"><td class="py-1">{{ $row['name'] }}</td><td class="py-1 text-right">− ৳{{ number_format((float) $row['amount'], 2) }}</td></tr>
@endforeach
<tr class="border-b"><td class="py-1">Advance recovery</td><td class="py-1 text-right">− ৳{{ number_format((float) $item->advance_recovery, 2) }}</td></tr>
<tr class="font-bold"><td class="py-2">Net pay</td><td class="py-2 text-right">৳{{ number_format((float) $item->net_pay, 2) }}</td></tr>
</table>
<p class="mt-4 text-xs text-slate-500">Status: {{ $item->status }} &middot; Run: {{ $item->run->status }}. This payslip is generated from the payroll snapshot taken when the run was created.</p>
</div>
@endsection
