<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Bikrify ERP — One Platform. Every Business. Complete Control.' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-white text-slate-800 antialiased">
<header class="border-b border-slate-200">
    <div class="mx-auto flex max-w-7xl items-center justify-between px-4 py-4 sm:px-6">
        <a href="{{ route('home') }}" class="flex items-center gap-2">
            <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-[#0F1E3A] font-bold text-white">B</span>
            <span class="text-lg font-bold text-[#0F1E3A]">Bikrify <span class="font-medium text-slate-500">ERP</span></span>
        </a>
        <nav class="hidden items-center gap-6 text-sm font-medium text-slate-600 md:flex">
            <a class="hover:text-slate-900" href="{{ route('features') }}">Features</a>
            <a class="hover:text-slate-900" href="{{ route('industries') }}">Industries</a>
            <a class="hover:text-slate-900" href="{{ route('solutions') }}">Solutions</a>
            <a class="hover:text-slate-900" href="{{ route('pricing') }}">Pricing</a>
            <a class="hover:text-slate-900" href="{{ route('about') }}">About</a>
            <a class="hover:text-slate-900" href="{{ route('contact') }}">Contact</a>
        </nav>
        <div class="flex items-center gap-2">
            @auth
                <a href="{{ auth()->user()->isPlatformAdmin() ? route('admin.dashboard') : route('app.dashboard') }}" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Open dashboard</a>
            @else
                <a href="{{ route('login') }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-slate-700">Log in</a>
                <a href="{{ route('register') }}" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Start free trial</a>
            @endauth
        </div>
    </div>
</header>
<main>@yield('content')</main>
<footer class="border-t border-slate-200 bg-slate-50">
    <div class="mx-auto grid max-w-7xl gap-8 px-4 py-10 text-sm sm:px-6 md:grid-cols-4">
        <div>
            <p class="font-bold text-[#0F1E3A]">Bikrify ERP</p>
            <p class="mt-2 text-slate-500">One Platform. Every Business. Complete Control.</p>
            <p class="mt-2 text-slate-500">Made in Bangladesh. Currency: BDT (৳). Timezone: Asia/Dhaka.</p>
        </div>
        <div>
            <p class="font-semibold">Product</p>
            <ul class="mt-2 space-y-1 text-slate-500">
                <li><a href="{{ route('features') }}">Features</a></li>
                <li><a href="{{ route('industries') }}">Industries</a></li>
                <li><a href="{{ route('pricing') }}">Pricing</a></li>
            </ul>
        </div>
        <div>
            <p class="font-semibold">Company</p>
            <ul class="mt-2 space-y-1 text-slate-500">
                <li><a href="{{ route('about') }}">About Bikrify</a></li>
                <li><a href="{{ route('contact') }}">Contact</a></li>
            </ul>
        </div>
        <div>
            <p class="font-semibold">Legal</p>
            <ul class="mt-2 space-y-1 text-slate-500">
                <li><a href="{{ route('privacy') }}">Privacy Policy</a></li>
                <li><a href="{{ route('terms') }}">Terms and Conditions</a></li>
            </ul>
        </div>
    </div>
    <p class="border-t border-slate-200 py-4 text-center text-xs text-slate-400">© {{ date('Y') }} Bikrify. All rights reserved.</p>
</footer>
</body>
</html>
