@extends('layouts.public')
@section('content')
<div class="mx-auto max-w-md px-4 py-12 sm:px-6">
<h1 class="text-2xl font-bold text-[#0F1E3A]">Accept your invitation</h1>
<p class="mt-2 text-sm text-slate-600">You were invited to join <strong>{{ $invitation->tenant->name }}</strong> as a {{ $invitation->role }}. Register with the invited email address.</p>
@if($errors->any())<div class="mt-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
<form method="POST" action="{{ route('invitations.accept', ['token' => request()->route('token')]) }}" class="mt-6 space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">@csrf
<div><label class="text-sm font-medium">Your name</label><input required name="name" value="{{ old('name') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Email (must match the invitation)</label><input required type="email" name="email" value="{{ old('email', $invitation->email) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Password</label><input required type="password" name="password" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Confirm password</label><input required type="password" name="password_confirmation" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<button class="w-full rounded-lg bg-[#0F1E3A] px-4 py-2.5 font-semibold text-white">Join {{ $invitation->tenant->name }}</button>
</form>
</div>
@endsection
