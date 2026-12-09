<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Bikrify Super Admin' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-slate-100 text-slate-800 antialiased">
<div class="flex min-h-screen">
    <aside class="hidden w-64 shrink-0 flex-col bg-[#0F1E3A] text-slate-200 md:flex">
        <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-2 px-5 py-5">
            <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-white font-bold text-[#0F1E3A]">B</span>
            <span class="text-lg font-bold text-white">Bikrify <span class="font-medium text-slate-300">Admin</span></span>
        </a>
        <nav class="flex-1 space-y-1 px-3 pb-4 text-sm">
            <a href="{{ route('admin.dashboard') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Dashboard</a>
            <a href="{{ route('admin.tenants') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Businesses</a>
            <a href="{{ route('admin.tenants.create') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Register Business</a>
            <a href="{{ route('admin.packages') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Packages</a>
            <a href="{{ route('admin.industry-profiles') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Industry Profiles</a>
            <a href="{{ route('admin.subscriptions') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Subscriptions</a>
            <a href="{{ route('admin.change-requests') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Plan Changes</a>
            <a href="{{ route('admin.payments') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Payments</a>
            <a href="{{ route('admin.agreements') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Custom Agreements</a>
            <a href="{{ route('admin.demo-requests') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Demo Requests</a>
            <a href="{{ route('admin.audit-logs') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Audit Logs</a>
            <a href="{{ route('home') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Public website</a>
        </nav>
        <div class="border-t border-white/10 px-5 py-4 text-xs text-slate-400">
            <p>{{ auth()->user()->name }} (Platform Admin)</p>
            <form method="POST" action="{{ route('logout') }}" class="mt-3">@csrf<button class="text-slate-200 underline">Log out</button></form>
        </div>
    </aside>
    <div class="flex min-w-0 flex-1 flex-col">
        <header class="border-b border-slate-200 bg-white px-4 py-3 sm:px-6"><p class="font-semibold text-slate-900">{{ $title ?? 'Super Admin' }}</p></header>
        <main class="flex-1 px-4 py-6 sm:px-6">
            @if(session('status'))<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>@endif
            @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
            @yield('content')
        </main>
    </div>
</div>
</body>
</html>
