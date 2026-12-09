@extends('layouts.app', ['title' => 'Pharmacy Settings'])
@section('content')
<h1 class="text-2xl font-bold">Pharmacy Settings</h1>
<p class="mt-1 text-sm text-slate-500">Expiry warning window and default prescription validity.</p>
<div class="mt-4"><livewire:tenant.pharmacy-settings-manager /></div>
@endsection
