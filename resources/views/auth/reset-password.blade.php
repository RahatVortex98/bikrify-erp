@extends('layouts.public')
@section('content')
<div class="mx-auto max-w-md px-4 py-12 sm:px-6">
<h1 class="text-2xl font-bold text-[#0F1E3A]">Choose a new password</h1>
@if($errors->any())<div class="mt-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
<form method="POST" action="{{ route('password.update') }}" class="mt-6 space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">@csrf
<input type="hidden" name="token" value="{{ $token }}">
<div><label class="text-sm font-medium">Email</label><input required type="email" name="email" value="{{ old('email', $email) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">New password</label><input required type="password" name="password" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Confirm new password</label><input required type="password" name="password_confirmation" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<button class="w-full rounded-lg bg-[#0F1E3A] px-4 py-2.5 font-semibold text-white">Reset password</button>
</form>
</div>
@endsection
