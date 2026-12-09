@extends('layouts.app', ['title' => 'Expenses'])
@section('content')
<h1 class="text-2xl font-bold">Expenses</h1>
<p class="mt-1 text-sm text-slate-500">Categories, approvals, payments and attachments. Journals post only when an expense is paid or accrued.</p>
<div class="mt-4"><livewire:tenant.expense-manager /></div>
@endsection
