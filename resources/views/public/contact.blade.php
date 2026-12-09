@extends('layouts.public')
@section('content')
<div class="mx-auto max-w-3xl px-4 py-12 sm:px-6">
<h1 class="text-3xl font-bold text-[#0F1E3A]">Contact &amp; request a demo</h1>
@if(session('status'))<div class="mt-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>@endif
<form method="POST" action="{{ route('demo.request') }}" class="mt-6 space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">@csrf
<div><label class="text-sm font-medium">Your name</label><input required name="name" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Business email</label><input required type="email" name="email" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Business name</label><input required name="business_name" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Phone (optional)</label><input name="phone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">What would you like to see? (optional)</label><textarea name="message" rows="4" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
<button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Request a demo</button>
</form>
<p class="mt-4 text-sm text-slate-500">No phone number, email address or social links are published here until the founder provides and verifies them.</p>
</div>
@endsection
