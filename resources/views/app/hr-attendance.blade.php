@extends('layouts.app', ['title' => 'Attendance'])
@section('content')
<h1 class="text-2xl font-bold">Attendance</h1>
<p class="mt-1 text-sm text-slate-500">Daily attendance records and monthly summaries. Late minutes use the configured shift start and late threshold.</p>
<div class="mt-4"><livewire:tenant.attendance-manager /></div>
@endsection
