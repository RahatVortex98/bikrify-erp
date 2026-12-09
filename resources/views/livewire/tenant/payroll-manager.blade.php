<div>
@if($message)<p class="mb-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror
<div class="grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Generate payroll run</h2>
<div class="mt-3 flex gap-2"><input wire:model="month" type="month" class="rounded-lg border border-slate-300 px-3 py-2"><select wire:model="branchId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">All branches</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select><button wire:click="generate" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Generate</button></div>
@error('month')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
<h2 class="mt-6 font-semibold">Runs</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Month</th><th>Branch</th><th>Status</th><th class="text-right">Net</th><th></th></tr></thead><tbody>
@foreach($runs as $r)<tr class="border-t"><td class="py-1">{{ $r->month }}{{ $r->is_supplementary ? ' (supp.)' : '' }}</td><td>{{ $r->branch?->name ?? 'All' }}</td><td>{{ $r->status }}</td><td class="text-right">৳{{ number_format((float) $r->total_net, 2) }}</td><td class="text-right"><button wire:click="selectRun({{ $r->id }})" class="underline">View</button></td></tr>@endforeach
</tbody></table>
{{ $runs->links() }}
<button wire:click="$set('showSupplementary', true)" class="mt-4 underline text-sm">Create supplementary run (correction)</button>
@if($showSupplementary)
<div class="mt-3 space-y-2 border-t pt-3">
<select wire:model="suppCorrectsId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Corrects run</option>@foreach($runs as $r)@if(in_array($r->status, ['approved','paid']))<option value="{{ $r->id }}">{{ $r->month }} — {{ $r->status }}</option>@endif@endforeach</select>
<input wire:model="suppMonth" type="month" class="w-full rounded-lg border border-slate-300 px-3 py-2">
@foreach($suppItems as $i => $row)
<div class="space-y-1 border rounded-lg p-2">
<select wire:model="suppItems.{{ $i }}.employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select employee</option>@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->name }}</option>@endforeach</select>
<div class="flex gap-2"><input wire:model="suppItems.{{ $i }}.earning_name" placeholder="Adjustment earning" class="flex-1 rounded-lg border border-slate-300 px-3 py-2"><input wire:model="suppItems.{{ $i }}.earning_amount" placeholder="Amount" class="w-28 rounded-lg border border-slate-300 px-3 py-2"></div>
<div class="flex gap-2"><input wire:model="suppItems.{{ $i }}.deduction_name" placeholder="Adjustment deduction" class="flex-1 rounded-lg border border-slate-300 px-3 py-2"><input wire:model="suppItems.{{ $i }}.deduction_amount" placeholder="Amount" class="w-28 rounded-lg border border-slate-300 px-3 py-2"></div>
<input wire:model="suppItems.{{ $i }}.notes" placeholder="Reason for correction" class="w-full rounded-lg border border-slate-300 px-3 py-2">
</div>
@endforeach
<button wire:click="addSuppRow" class="underline text-sm">Add employee</button>
<button wire:click="createSupplementary" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create supplementary run</button>
</div>
@endif
</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
@if($selected)
<h2 class="font-semibold">Run {{ $selected->month }}{{ $selected->is_supplementary ? ' (supplementary, corrects #'.$selected->corrects_run_id.')' : '' }} — {{ $selected->status }}</h2>
<p class="text-sm text-slate-500">Period {{ $selected->period_start->toDateString() }} → {{ $selected->period_end->toDateString() }} &middot; Gross ৳{{ number_format((float) $selected->total_gross, 2) }} &middot; Deductions ৳{{ number_format((float) $selected->total_deductions, 2) }} &middot; Net ৳{{ number_format((float) $selected->total_net, 2) }}</p>
<div class="mt-3 flex flex-wrap gap-2">
@if($selected->status==='draft')<button wire:click="regenerate" class="rounded-lg bg-slate-700 px-3 py-1.5 text-white text-sm">Regenerate draft</button><button wire:click="deleteRun" class="rounded-lg bg-red-600 px-3 py-1.5 text-white text-sm">Delete draft</button>@endif
@if($selected->status==='draft')<button wire:click="approve" class="rounded-lg bg-[#0F1E3A] px-3 py-1.5 text-white text-sm">Approve (posts journals)</button>@endif
@if($selected->status==='approved')<select wire:model="payAccountId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm"><option value="">Payment account</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }} ({{ $a->type }})</option>@endforeach</select><select wire:model="payMethod" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm"><option value="bank">Bank</option><option value="cash">Cash</option></select><button wire:click="pay" class="rounded-lg bg-[#0F1E3A] px-3 py-1.5 text-white text-sm">Pay run</button>@endif
</div>
<table class="mt-3 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Employee</th><th class="text-right">Gross</th><th class="text-right">Deductions</th><th class="text-right">Advance rec.</th><th class="text-right">Net</th><th></th></tr></thead><tbody>
@foreach($selected->items as $item)<tr class="border-t"><td class="py-1">{{ $item->employee?->name }}</td><td class="text-right">{{ number_format((float) $item->gross_pay, 2) }}</td><td class="text-right">{{ number_format((float) $item->deductions_total, 2) }}</td><td class="text-right">{{ number_format((float) $item->advance_recovery, 2) }}</td><td class="text-right">{{ number_format((float) $item->net_pay, 2) }}</td><td class="text-right"><a class="underline" href="{{ route('app.hr.payslip', $item) }}">Payslip</a></td></tr>@endforeach
</tbody></table>
<p class="mt-3 text-xs text-slate-500">Each item stores the full snapshot: salary structure, attendance, leave, earnings, deductions and calculation details. Editing a structure or attendance afterwards never changes this run.</p>
@else
<p class="text-sm text-slate-500">Select a run to view its items and actions.</p>
@endif
</div>
</div>
</div>
