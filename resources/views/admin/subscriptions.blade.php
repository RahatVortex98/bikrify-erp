@extends('layouts.admin', ['title' => 'Subscriptions'])
@section('content')
<h1 class="text-2xl font-bold">Subscriptions</h1>
<form method="GET" class="mt-4"><select name="status" onchange="this.form.submit()" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All statuses</option>@foreach(['trial','pending_payment','active','grace','expired','suspended','cancelled'] as $s)<option value="{{ $s }}" @selected(request('status')===$s)>{{ $s }}</option>@endforeach</select></form>
<div class="mt-4 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="px-4 py-3">Business</th><th>Plan</th><th>Status</th><th>Cycle</th><th>Ends</th><th></th></tr></thead><tbody>
@foreach($subscriptions as $s)<tr class="border-t"><td class="px-4 py-3">{{ $s->tenant->name }}</td><td>{{ $s->plan->name }}</td><td>{{ $s->status }}</td><td>{{ $s->billing_cycle }}</td><td>{{ $s->ends_at?->format('d M Y') }}</td><td><a class="font-semibold text-[#0F1E3A]" href="{{ route('admin.tenants.show', $s->tenant) }}">View</a></td></tr>@endforeach
@if($subscriptions->isEmpty())<tr><td colspan="6" class="px-4 py-6 text-slate-500">No subscriptions yet.</td></tr>@endif
</tbody></table>
</div>
<div class="mt-4">{{ $subscriptions->links() }}</div>
@endsection
