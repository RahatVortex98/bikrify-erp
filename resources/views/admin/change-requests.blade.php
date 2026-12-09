@extends('layouts.admin', ['title' => 'Plan Change Requests'])
@section('content')
<h1 class="text-2xl font-bold">Plan change requests</h1>
@if($errors->any())<div class="mt-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
<form method="GET" class="mt-4"><select name="status" onchange="this.form.submit()" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All statuses</option>@foreach(['pending','approved','rejected','cancelled'] as $s)<option value="{{ $s }}" @selected(request('status')===$s)>{{ $s }}</option>@endforeach</select></form>
<div class="mt-4 space-y-4">
@foreach($requests as $r)
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<p class="font-semibold">{{ $r->tenant->name }}: {{ $r->fromPlan->name ?? 'No plan' }} → {{ $r->toPlan->name }} ({{ $r->billing_cycle }}) — {{ $r->status }}</p>
<p class="mt-1 text-sm text-slate-500">Payment: {{ $r->payment ? '৳'.number_format($r->payment->amount, 2).' via '.$r->payment->method.' ('.$r->payment->status.')' : '—' }} · Requested {{ $r->created_at->format('d M Y H:i') }}@if($r->request_note) · Note: {{ $r->request_note }}@endif</p>
@if($r->status==='pending')
<form method="POST" action="{{ route('admin.change-requests.review', $r) }}" class="mt-3 flex gap-2">@csrf<input name="review_note" placeholder="Review note" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><button name="decision" value="approved" class="rounded-lg bg-emerald-600 px-3 py-2 text-sm text-white">Approve &amp; apply</button><button name="decision" value="rejected" class="rounded-lg bg-red-600 px-3 py-2 text-sm text-white">Reject</button></form>
@endif
</div>
@endforeach
@if($requests->isEmpty())<p class="text-slate-500">No plan change requests yet.</p>@endif
</div>
<div class="mt-4">{{ $requests->links() }}</div>
@endsection
