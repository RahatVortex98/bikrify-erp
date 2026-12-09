<div>
@if($message)<p class="mb-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror
<div class="grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">New leave type</h2>
<div class="mt-3 space-y-2"><input wire:model="typeName" placeholder="Type name (e.g. Annual leave)" class="w-full rounded-lg border border-slate-300 px-3 py-2"><input wire:model="typeDays" type="number" min="0" placeholder="Days per year" class="w-full rounded-lg border border-slate-300 px-3 py-2"><label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="typePaid"> Paid leave</label><button wire:click="createType" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create type</button></div>
<h2 class="mt-6 font-semibold">Request leave</h2>
<div class="mt-3 space-y-2">
<select wire:model="employeeId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select employee</option>@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->name }}</option>@endforeach</select>
<select wire:model="leaveTypeId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select leave type</option>@foreach($types as $t)<option value="{{ $t->id }}">{{ $t->name }} ({{ $t->is_paid ? 'paid' : 'unpaid' }})</option>@endforeach</select>
<input wire:model="startDate" type="date" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="endDate" type="date" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="reason" placeholder="Reason" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<button wire:click="request" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Submit request</button>
@error('dates')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
@error('balance')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
<h2 class="mt-6 font-semibold">Remaining paid balances (this year)</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Employee</th>@foreach($types as $t)<th>{{ $t->name }}</th>@endforeach</tr></thead><tbody>
@foreach($employees as $e)<tr class="border-t"><td class="py-1">{{ $e->name }}</td>@foreach($types as $t)<td>{{ $balances[$e->id][$t->id] ?? 0 }}</td>@endforeach</tr>@endforeach
</tbody></table>
</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Requests</h2>
<table class="mt-3 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Employee</th><th>Type</th><th>Dates</th><th>Days</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($requests as $r)<tr class="border-t"><td class="py-1">{{ $r->employee?->name }}</td><td>{{ $r->leaveType?->name }}</td><td>{{ $r->start_date->toDateString() }} → {{ $r->end_date->toDateString() }}</td><td>{{ $r->total_days }}</td><td>{{ $r->status }}</td><td class="text-right">@if($r->status==='pending')<button wire:click="review({{ $r->id }}, 'approved')" class="underline">Approve</button> <button wire:click="review({{ $r->id }}, 'rejected')" class="underline">Reject</button>@endif</td></tr>@endforeach
</tbody></table>
{{ $requests->links() }}
</div>
</div>
</div>
