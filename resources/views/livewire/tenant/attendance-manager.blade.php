<div>
@if($message)<p class="mb-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror
<div class="grid gap-4 lg:grid-cols-3">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Record attendance</h2>
<div class="mt-3 space-y-2">
<select wire:model="employeeId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select employee</option>@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->name }} ({{ $e->employee_code }})</option>@endforeach</select>
<input wire:model="workDate" type="date" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<select wire:model="status" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="present">Present</option><option value="absent">Absent</option><option value="late">Late</option><option value="half_day">Half day</option><option value="leave">On leave</option></select>
<input wire:model="checkIn" type="time" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="checkOut" type="time" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<button wire:click="record" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Save record</button>
@error('work_date')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
<div class="flex items-center gap-2"><h2 class="font-semibold">Monthly summary</h2><input wire:model.live="month" type="month" class="rounded-lg border border-slate-300 px-3 py-1"></div>
<table class="mt-3 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Employee</th><th>Working days</th><th>Present</th><th>Absent</th><th>Late</th><th>Half day</th><th>Leave</th></tr></thead><tbody>
@foreach($employees as $e)<tr class="border-t"><td class="py-1">{{ $e->name }}</td><td>{{ $summaries[$e->id]['working_days'] }}</td><td>{{ $summaries[$e->id]['counts']['present'] }}</td><td>{{ $summaries[$e->id]['counts']['absent'] }}</td><td>{{ $summaries[$e->id]['counts']['late'] }}</td><td>{{ $summaries[$e->id]['counts']['half_day'] }}</td><td>{{ $summaries[$e->id]['counts']['leave'] }}</td></tr>@endforeach
</tbody></table>
<h2 class="mt-5 font-semibold">Recent records</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Date</th><th>Employee</th><th>Status</th><th>Late (min)</th></tr></thead><tbody>
@foreach($records as $r)<tr class="border-t"><td class="py-1">{{ $r->work_date->toDateString() }}</td><td>{{ $r->employee?->name }}</td><td>{{ $r->status }}</td><td>{{ $r->minutes_late }}</td></tr>@endforeach
</tbody></table>
</div>
</div>
</div>
