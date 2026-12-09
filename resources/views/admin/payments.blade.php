@extends('layouts.admin', ['title' => 'Payments'])
@section('content')
<h1 class="text-2xl font-bold">Payments</h1>
<p class="mt-1 text-sm text-slate-500">Manual verification: approve to activate/extend the subscription, reject with a note.</p>
<form method="GET" class="mt-4"><select name="status" onchange="this.form.submit()" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All statuses</option><option value="pending" @selected(request('status')==='pending')>Pending</option><option value="approved" @selected(request('status')==='approved')>Approved</option><option value="rejected" @selected(request('status')==='rejected')>Rejected</option></select></form>
<div class="mt-4 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="px-4 py-3">Business</th><th>Plan</th><th>Method</th><th>Amount</th><th>Reference</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($payments as $p)<tr class="border-t align-top"><td class="px-4 py-3">{{ $p->tenant->name }}</td><td>{{ $p->plan->name }}</td><td>{{ $p->method }}</td><td>৳{{ number_format($p->amount, 2) }}</td><td>{{ $p->transaction_reference }}<br><span class="text-xs text-slate-400">{{ $p->sender_number }}</span></td><td>{{ $p->status }}</td>
<td>@if($p->status==='pending')<form method="POST" action="{{ route('admin.payments.review', $p) }}" class="flex gap-2">@csrf<input name="review_note" placeholder="Note" class="rounded-lg border border-slate-300 px-2 py-1 text-sm"><button name="decision" value="approved" class="rounded-lg bg-emerald-600 px-3 py-1 text-white">Approve</button><button name="decision" value="rejected" class="rounded-lg bg-red-600 px-3 py-1 text-white">Reject</button></form>@endif</td></tr>@endforeach
@if($payments->isEmpty())<tr><td colspan="7" class="px-4 py-6 text-slate-500">No payments yet.</td></tr>@endif
</tbody></table>
</div>
<div class="mt-4">{{ $payments->links() }}</div>
@endsection
