@extends('layouts.admin', ['title' => 'Packages'])
@section('content')
<h1 class="text-2xl font-bold">Packages</h1>
<p class="mt-1 text-sm text-slate-500">Create, edit, activate, deactivate and archive subscription packages. Modules, features and limits are configured per package and enforced by the entitlement engine.</p>
<div class="mt-6"><livewire:admin.package-manager /></div>
@endsection
