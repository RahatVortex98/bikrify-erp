<div>
<div class="grid grid-cols-2 gap-4 md:grid-cols-5">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Active employees</p><p class="text-2xl font-bold">{{ $activeEmployees }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Present today</p><p class="text-2xl font-bold">{{ $presentToday }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Pending leave</p><p class="text-2xl font-bold">{{ $pendingLeave }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Draft payroll runs</p><p class="text-2xl font-bold">{{ $draftRuns }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Outstanding advances</p><p class="text-2xl font-bold">৳{{ number_format($outstandingAdvances, 2) }}</p></div>
</div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Recent payroll runs</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Month</th><th>Status</th><th class="text-right">Net pay</th></tr></thead><tbody>
@foreach($recentRuns as $run)<tr class="border-t"><td class="py-1">{{ $run->month }}{{ $run->is_supplementary ? ' (supplementary)' : '' }}</td><td>{{ $run->status }}</td><td class="text-right">৳{{ number_format((float) $run->total_net, 2) }}</td></tr>@endforeach
</tbody></table>
<div class="mt-3 flex gap-4 text-sm">
<a class="underline" href="{{ route('app.hr.employees') }}">Employees</a><a class="underline" href="{{ route('app.hr.attendance') }}">Attendance</a><a class="underline" href="{{ route('app.hr.leave') }}">Leave</a><a class="underline" href="{{ route('app.hr.payroll') }}">Payroll</a><a class="underline" href="{{ route('app.hr.advances') }}">Advances</a><a class="underline" href="{{ route('app.hr.settings') }}">HR Settings</a>
</div>
</div>
</div>
