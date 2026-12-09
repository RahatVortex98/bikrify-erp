@extends('layouts.public')
@section('content')
<div class="mx-auto max-w-md px-4 py-12 sm:px-6">
<h1 class="text-2xl font-bold text-[#0F1E3A]">Invitation not valid</h1>
<p class="mt-2 text-sm text-slate-600">This invitation link is invalid, has expired, or has already been used. Please ask the business owner for a new invitation.</p>
<a class="mt-4 inline-block font-semibold text-[#0F1E3A]" href="{{ route('home') }}">Back to Bikrify ERP →</a>
</div>
@endsection
