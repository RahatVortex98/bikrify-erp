@extends('layouts.admin', ['title' => 'Demo Requests'])
@section('content')
<h1 class="text-2xl font-bold">Demo requests</h1>
<form method="GET" class="mt-4"><select name="status" onchange="this.form.submit()" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All statuses</option>@foreach(['new','contacted','converted','closed'] as $s)<option value="{{ $s }}" @selected(request('status')===$s)>{{ $s }}</option>@endforeach</select></form>
<div class="mt-4 space-y-4">
@foreach($demos as $d)
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<p class="font-semibold">{{ $d->business_name }} — {{ $d->name }} ({{ $d->email }})</p>
<p class="mt-1 text-sm text-slate-500">{{ $d->phone }} · {{ $d->created_at->format('d M Y H:i') }} · {{ $d->message }}</p>
<form method="POST" action="{{ route('admin.demo-requests.update', $d) }}" class="mt-3 flex flex-wrap gap-2">@csrf @method('PATCH')
<select name="status" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">@foreach(['new','contacted','converted','closed'] as $s)<option value="{{ $s }}" @selected($d->status===$s)>{{ $s }}</option>@endforeach</select>
<input name="admin_note" value="{{ $d->admin_note }}" placeholder="Internal note" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
<button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Save</button></form>
</div>
@endforeach
@if($demos->isEmpty())<p class="text-slate-500">No demo requests yet.</p>@endif
</div>
<div class="mt-4">{{ $demos->links() }}</div>
@endsection
