<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Bikrify ERP' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="bg-slate-100 text-slate-800 antialiased">
<div class="flex min-h-screen">
    <aside class="hidden w-64 shrink-0 flex-col bg-[#0F1E3A] text-slate-200 md:flex">
        <a href="{{ route('app.dashboard') }}" class="flex items-center gap-2 px-5 py-5">
            <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-white font-bold text-[#0F1E3A]">B</span>
            <span class="text-lg font-bold text-white">Bikrify <span class="font-medium text-slate-300">ERP</span></span>
        </a>
        <nav class="flex-1 space-y-1 px-3 pb-4 text-sm">
            <p class="px-2 pt-2 pb-1 text-xs font-semibold tracking-wide text-slate-400 uppercase">{{ $tenant->name ?? 'Workspace' }}</p>
            @foreach(($modules ?? []) as $module)
                <a href="{{ route('app.dashboard') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">{{ $module->name }}</a>
            @endforeach
            @if(empty($modules))
                <a href="{{ route('app.dashboard') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Dashboard</a>
            @endif
            @php $navTenant = \App\Support\Tenancy\TenantContext::get(); $ent = $navTenant ? app(\App\Services\EntitlementService::class) : null; @endphp
            @if($ent && $ent->moduleEnabled($navTenant, 'products'))
                <a href="{{ route('app.products') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Products</a>
                <a href="{{ route('app.catalog') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Catalog Settings</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'inventory'))
                <a href="{{ route('app.inventory') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Inventory</a>
                <a href="{{ route('app.inventory.operations') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Stock Operations</a>
                <a href="{{ route('app.inventory.counts') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Stock Counts</a>
            @endif
            @if($ent && $ent->featureEnabled($navTenant, 'inventory.transfers'))
                <a href="{{ route('app.inventory.transfers') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Stock Transfers</a>
            @endif
            @if($ent && $ent->featureEnabled($navTenant, 'inventory.adjustments'))
                <a href="{{ route('app.inventory.adjustments') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Stock Adjustments</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'purchases'))
                <a href="{{ route('app.purchases') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Purchases</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'suppliers'))
                <a href="{{ route('app.suppliers') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Suppliers</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'pos'))
                <a href="{{ route('app.pos') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Point of Sale</a>
                <a href="{{ route('app.registers') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Cash Registers</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'sales'))
                <a href="{{ route('app.sales') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Sales</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'customers'))
                <a href="{{ route('app.customers') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Customers</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'reports'))
                <a href="{{ route('app.reports') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Sales Reports</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'expenses'))
                <a href="{{ route('app.expenses') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Expenses</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'accounting'))
                <a href="{{ route('app.accounting') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Accounting</a>
                <a href="{{ route('app.accounting.chart') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Chart of Accounts</a>
                <a href="{{ route('app.accounting.journals') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Journal Entries</a>
                <a href="{{ route('app.accounting.ledger') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">General Ledger</a>
                <a href="{{ route('app.accounting.reports') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Financial Reports</a>
                <a href="{{ route('app.accounting.cash-bank') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Cash &amp; Bank</a>
                <a href="{{ route('app.accounting.receivables') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Receivables</a>
                <a href="{{ route('app.accounting.payables') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Payables</a>
                <a href="{{ route('app.accounting.settings') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Accounting Settings</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'hr'))
                <a href="{{ route('app.hr') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">HR &amp; Payroll</a>
                <a href="{{ route('app.hr.employees') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Employees</a>
                <a href="{{ route('app.hr.attendance') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Attendance</a>
                <a href="{{ route('app.hr.leave') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Leave</a>
                <a href="{{ route('app.hr.payroll') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Payroll</a>
                <a href="{{ route('app.hr.advances') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Salary Advances</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'pharmacy'))
                <a href="{{ route('app.pharmacy') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Pharmacy</a>
                <a href="{{ route('app.pharmacy.medicines') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Medicines</a>
                <a href="{{ route('app.pharmacy.batches') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Batches</a>
                <a href="{{ route('app.pharmacy.prescriptions') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Prescriptions</a>
                <a href="{{ route('app.pharmacy.dispense') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Dispense</a>
                <a href="{{ route('app.pharmacy.recalls') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Recalls</a>
                <a href="{{ route('app.pharmacy.reports') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Pharmacy Reports</a>
            @endif
            @if($ent && $ent->moduleEnabled($navTenant, 'production'))
                <a href="{{ route('app.manufacturing') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Manufacturing</a>
                <a href="{{ route('app.manufacturing.boms') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Bills of Materials</a>
                <a href="{{ route('app.manufacturing.plans') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Production Plans</a>
                <a href="{{ route('app.manufacturing.orders') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Production Orders</a>
                <a href="{{ route('app.manufacturing.quality') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Quality &amp; Rework</a>
                <a href="{{ route('app.manufacturing.reports') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Manufacturing Reports</a>
            @endif
            <a href="{{ route('app.onboarding') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Onboarding</a>
            <a href="{{ route('app.settings') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Business Settings</a>
            <a href="{{ route('app.billing.history') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Billing History</a>
            <a href="{{ route('billing.notice') }}" class="block rounded-lg px-3 py-2 hover:bg-white/10 hover:text-white">Billing &amp; Subscription</a>
        </nav>
        <div class="border-t border-white/10 px-5 py-4 text-xs text-slate-400">
            <p>{{ auth()->user()->name }}</p>
            <p>{{ auth()->user()->email }}</p>
            <form method="POST" action="{{ route('logout') }}" class="mt-3">@csrf
                <button class="text-slate-200 underline">Log out</button>
            </form>
        </div>
    </aside>
    <div class="flex min-w-0 flex-1 flex-col">
        <header class="flex items-center justify-between border-b border-slate-200 bg-white px-4 py-3 sm:px-6">
            <p class="font-semibold text-slate-900">{{ $title ?? 'Dashboard' }}</p>
            <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-700">{{ $plan->name ?? 'Trial' }} plan</span>
        </header>
        <main class="flex-1 px-4 py-6 sm:px-6">
            @if(session('status'))<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>@endif
            @if(session('error'))<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>@endif
            @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
            @yield('content')
        </main>
    </div>
</div>
@livewireScripts
</body>
</html>
