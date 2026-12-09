@extends('layouts.admin', ['title' => 'Audit Logs'])
@section('content')
<h1 class="text-2xl font-bold">Audit logs</h1>
<p class="mt-1 text-sm text-slate-500">Actor, action, tenant, record and before/after values. Passwords and secret tokens are never logged.</p>
<form method="GET" class="mt-4 flex flex-wrap gap-2">
<select name="tenant_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All tenants (incl. platform)</option>@foreach($tenants as $t)<option value="{{ $t->id }}" @selected((string) request('tenant_id') === (string) $t->id)>{{ $t->name }}</option>@endforeach</select>
<input name="action" value="{{ request('action') }}" placeholder="Filter by action" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
<button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Filter</button>
</form>
<div class="mt-4 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="px-4 py-3">When</th><th>Actor</th><th>Action</th><th>Tenant</th><th>Record</th><th>Change</th></tr></thead><tbody>
@foreach($logs as $log)<tr class="border-t align-top"><td class="px-4 py-3 whitespace-nowrap">{{ $log->created_at->format('d M Y H:i') }}</td><td>{{ $log->user?->email ?? $log->actor_type }}</td><td>{{ $log->action }}</td><td>{{ $log->tenant_id ?? '—' }}</td><td>{{ $log->auditable_type ? class_basename($log->auditable_type).' #'.$log->auditable_id : '—' }}</td><td class="max-w-xs break-words text-xs text-slate-500">{{ $log->after ? json_encode($log->after) : '' }}</td></tr>@endforeach
@if($logs->isEmpty())<tr><td colspan="6" class="px-4 py-6 text-slate-500">No audit entries yet.</td></tr>@endif
</tbody></table>
</div>
<div class="mt-4">{{ $logs->links() }}</div>
@endsection
