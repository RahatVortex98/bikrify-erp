<div>
@if($message)<p class="mb-3 rounded bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
<div class="flex gap-3">
<input wire:model.live="search" placeholder="Search batch number…" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
<select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All statuses</option><option value="active">Active</option><option value="quarantined">Quarantined</option><option value="recalled">Recalled</option><option value="expired">Expired</option></select>
</div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Batch</th><th>Product</th><th>Status</th><th>Expiry</th><th>Manufacturer</th><th></th></tr></thead><tbody>
@foreach($batches as $b)<tr class="border-t"><td class="py-1">{{ $b->batch_number }}</td><td>{{ $b->product->name }}</td><td>{{ $b->effectiveStatus() }}</td><td>{{ $b->expiry_date?->toDateString() ?? '—' }}</td><td>{{ $b->manufacturer ?? '—' }}</td>
<td class="text-right"><button wire:click="$set('selectedBatchId', {{ $b->id }})" class="underline">Trace</button>
@if($b->status === 'active') <input wire:model="quarantineReason" placeholder="Reason" class="rounded border border-slate-300 px-2 py-1 text-xs"> <button wire:click="quarantine({{ $b->id }})" class="underline">Quarantine</button>@endif
@if($b->status === 'quarantined') <button wire:click="release({{ $b->id }})" class="underline">Release</button>@endif</td></tr>@endforeach
</tbody></table>{{ $batches->links() }}
</div>
@if($trace)
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Traceability — {{ $trace['batch']->batch_number }}</h2>
<p class="text-sm text-slate-500">Stock: {{ $trace['stock']['quantity'] }} on hand, {{ $trace['stock']['available'] }} available (ledger totals).</p>
<h3 class="mt-3 font-semibold text-sm">Stock movements</h3>
<table class="mt-1 w-full text-sm"><tbody>@foreach($trace['movements'] as $m)<tr class="border-t"><td class="py-1">{{ $m->created_at?->toDateString() }}</td><td>{{ $m->movement_type }}</td><td>{{ $m->quantity }}</td><td>{{ $m->reference_type }} #{{ $m->reference_id }}</td></tr>@endforeach</tbody></table>
<h3 class="mt-3 font-semibold text-sm">Purchase receipts</h3>
<table class="mt-1 w-full text-sm"><tbody>@foreach($trace['purchases'] as $ri)<tr class="border-t"><td class="py-1">Receipt #{{ $ri->purchase_receipt_id }}</td><td>{{ $ri->quantity }}</td><td>{{ $ri->receipt->purchase->supplier->name ?? '' }}</td></tr>@endforeach</tbody></table>
</div>
@endif
</div>
