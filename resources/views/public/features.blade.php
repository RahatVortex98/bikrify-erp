@extends('layouts.public')
@section('content')
<div class="mx-auto max-w-7xl px-4 py-12 sm:px-6">
<h1 class="text-3xl font-bold text-[#0F1E3A]">Features</h1>
<p class="mt-3 max-w-3xl text-slate-600">Bikrify ERP is one connected system: POS and sales, products and variants, inventory and warehouses, purchases and suppliers, customers and dues, expenses, reports — with accounting, HR and manufacturing available on higher packages. Industry capabilities (pharmacy batches and FEFO, serial tracking, clothing variants, unit conversions) activate with your industry profile and package.</p>
<ul class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
@foreach(['POS & barcode billing','Inventory & stock movements','Purchases & goods receiving','Customer & supplier ledgers','Expenses & approvals','Reports & exports','Multi-branch control','Audit logs & permissions'] as $f)
<li class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm font-medium">{{ $f }}</li>
@endforeach
</ul>
<p class="mt-6 text-sm text-slate-500">Features shown here are available subject to your package and entitlements. Unavailable modules are not displayed inside your workspace.</p>
</div>
@endsection
