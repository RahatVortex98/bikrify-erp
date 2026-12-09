@extends('layouts.public')
@section('content')
<div class="mx-auto max-w-md px-4 py-12 sm:px-6">
<h1 class="text-2xl font-bold text-[#0F1E3A]">Verify your email</h1>
<p class="mt-2 text-sm text-slate-600">Thanks for registering. Before getting started, please verify your email address by clicking the link we emailed you. If you did not receive it, request another below.</p>
@if(session('status'))<div class="mt-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>@endif
<form method="POST" action="{{ route('verification.send') }}" class="mt-6">@csrf<button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Resend verification email</button></form>
<a class="mt-4 inline-block text-sm font-semibold text-[#0F1E3A]" href="{{ route('app.dashboard') }}">Continue to dashboard →</a>
</div>
@endsection
