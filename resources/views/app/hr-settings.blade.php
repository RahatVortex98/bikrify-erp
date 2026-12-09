@extends('layouts.app', ['title' => 'HR Settings'])
@section('content')
<h1 class="text-2xl font-bold">HR Settings</h1>
<p class="mt-1 text-sm text-slate-500">Working days, shift start, late rules and advance recovery policy. No statutory rates are configured here.</p>
<div class="mt-4"><livewire:tenant.hr-settings-manager /></div>
@endsection
