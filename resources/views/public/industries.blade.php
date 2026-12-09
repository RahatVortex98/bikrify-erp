@extends('layouts.public')
@section('content')
<div class="mx-auto max-w-7xl px-4 py-12 sm:px-6">
<h1 class="text-3xl font-bold text-[#0F1E3A]">Industries</h1>
<p class="mt-3 text-slate-600">One ERP, configured per industry. Select your business type at registration.</p>
<div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
@foreach($profiles as $profile)
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">{{ $profile->name }}</h2><p class="mt-1 text-sm text-slate-500">{{ $profile->description }}</p><a class="mt-3 inline-block text-sm font-semibold text-[#0F1E3A]" href="{{ route('register', ['industry' => $profile->slug]) }}">Register →</a></div>
@endforeach
</div>
</div>
@endsection
