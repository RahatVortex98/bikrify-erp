<div>
@if($message)<p class="mb-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror
<div class="grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">New salary advance</h2>
<div class="mt-3 space-y-2">
<select wire:model="employeeId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select employee</option>@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->name }}</option>@endforeach</select>
<input wire:model="amount" placeholder="Amount" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="advanceDate" type="date" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<select wire:model="paymentMethod" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="cash">Cash</option><option value="bank">Bank</option></select>
<select wire:model="accountId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Payment account (required at payment)</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }} ({{ $a->type }})</option>@endforeach</select>
<input wire:model="notes" placeholder="Notes" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<button wire:click="create" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create advance</button>
@error('amount')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Advances</h2>
<table class="mt-3 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Employee</th><th class="text-right">Amount</th><th class="text-right">Recovered</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($advances as $a)<tr class="border-t"><td class="py-1">{{ $a->employee?->name }}</td><td class="text-right">{{ number_format((float) $a->amount, 2) }}</td><td class="text-right">{{ number_format((float) $a->recovered_amount, 2) }}</td><td>{{ $a->status }}</td><td class="text-right">@if($a->status==='draft')<button wire:click="approve({{ $a->id }})" class="underline">Approve</button> <button wire:click="reject({{ $a->id }})" class="underline">Reject</button>@endif @if($a->status==='approved')<button wire:click="pay({{ $a->id }})" class="underline">Pay</button>@endif</td></tr>@endforeach
</tbody></table>
{{ $advances->links() }}
</div>
</div>
</div>
