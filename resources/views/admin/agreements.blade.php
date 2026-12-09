@extends('layouts.admin', ['title' => 'Custom Agreements'])
@section('content')
<h1 class="text-2xl font-bold">Custom agreements</h1>
<p class="mt-1 text-sm text-slate-500">Open a business to create or edit its custom enterprise agreement and manually assigned entitlements. Agreements use the same core application — no separate codebase per customer.</p>
<p class="mt-4 text-sm"><a class="font-semibold text-[#0F1E3A]" href="{{ route('admin.tenants') }}">Browse businesses →</a></p>
@endsection
