@extends('layouts.public')
@section('content')
<section class="bg-[#0F1E3A] text-white">
    <div class="mx-auto max-w-7xl px-4 py-16 sm:px-6 sm:py-20">
        <p class="text-sm font-semibold tracking-wide text-sky-300 uppercase">One ERP. Every Business. One Connected Platform.</p>
        <h1 class="mt-3 max-w-3xl text-4xl font-bold sm:text-5xl">One Platform. Every Business. Complete Control.</h1>
        <p class="mt-4 max-w-2xl text-lg text-slate-300">Bikrify ERP brings sales, inventory, purchases, customers, suppliers and finance together for shops, pharmacies, wholesalers and factories — in one subscription, with your data kept separate and secure.</p>
        <div class="mt-8 flex flex-wrap gap-3">
            <a href="{{ route('register') }}" class="rounded-lg bg-white px-5 py-3 font-semibold text-[#0F1E3A]">Start free trial</a>
            <a href="{{ route('pricing') }}" class="rounded-lg border border-white/40 px-5 py-3 font-semibold text-white">See pricing</a>
            <a href="{{ route('contact') }}" class="rounded-lg border border-white/40 px-5 py-3 font-semibold text-white">Request a demo</a>
        </div>
    </div>
</section>
<section class="mx-auto max-w-7xl px-4 py-12 sm:px-6">
    <h2 class="text-2xl font-bold text-[#0F1E3A]">Built for the way your business works</h2>
    <p class="mt-2 text-slate-500">Choose your industry when you register. Bikrify activates the modules, product fields and workflows that fit — and hides the rest.</p>
    <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach($profiles as $profile)
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="font-semibold">{{ $profile->name }}</h3>
            <p class="mt-1 text-sm text-slate-500">{{ $profile->description }}</p>
            <a class="mt-3 inline-block text-sm font-semibold text-[#0F1E3A]" href="{{ route('register', ['industry' => $profile->slug]) }}">Start with this industry →</a>
        </div>
        @endforeach
    </div>
</section>
<section class="bg-slate-50">
    <div class="mx-auto max-w-7xl px-4 py-12 sm:px-6">
        <h2 class="text-2xl font-bold text-[#0F1E3A]">Everything connected</h2>
        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach(['Fast POS with barcode scanning','Inventory with batch & expiry tracking','Purchases, suppliers & dues','Customers, credit & statements','Double-entry accounting (Professional+)','HR, attendance & payroll (Professional+)','Multi-branch & warehouse control','Manufacturing: BOM & production (Enterprise)','Pharmacy: FEFO batch dispensing (Enterprise)'] as $f)
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="font-medium">{{ $f }}</p></div>
            @endforeach
        </div>
    </div>
</section>
@include('public.partials.pricing-table')
@endsection
