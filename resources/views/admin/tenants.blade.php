@extends('layouts.admin', ['title' => 'Businesses'])
@section('content')
<h1 class="text-2xl font-bold">Businesses</h1>
<form method="GET" class="mt-4 flex flex-wrap gap-2">
<input name="q" value="{{ request('q') }}" placeholder="Search name or email" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
<select name="industry" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All industries</option>@foreach($profiles as $p)<option value="{{ $p->id }}" @selected(request('industry') == $p->id)>{{ $p->name }}</option>@endforeach</select>
<select name="status" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All statuses</option><option value="active" @selected(request('status')==='active')>Active</option><option value="suspended" @selected(request('status')==='suspended')>Suspended</option><option value="pending" @selected(request('status')==='pending')>Pending</option></select>
<button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Filter</button>
</form>
<div class="mt-4 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="px-4 py-3">Business</th><th>Industry</th><th>Plan</th><th>Status</th><th>Created</th><th></th></tr></thead><tbody>
@foreach($tenants as $t)<tr class="border-t"><td class="px-4 py-3 font-medium">{{ $t->name }}<br><span class="text-xs text-slate-400">{{ $t->email }}</span></td><td>{{ $t->industryProfile->name ?? '—' }}</td><td>{{ $t->subscriptions->first()?->plan->name ?? '—' }} ({{ $t->subscriptions->first()?->status ?? '—' }})</td><td>{{ $t->status }}</td><td>{{ $t->created_at->format('d M Y') }}</td><td><a class="font-semibold text-[#0F1E3A]" href="{{ route('admin.tenants.show', $t) }}">View</a></td></tr>@endforeach
@if($tenants->isEmpty())<tr><td colspan="6" class="px-4 py-6 text-slate-500">No businesses match.</td></tr>@endif
</tbody></table>
</div>
<div class="mt-4">{{ $tenants->links() }}</div>
@endsection
