<div>
@if($message)<p class="mb-3 rounded bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
@error('prescription')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
@error('quantity')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
@error('batch')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
@if(!$prescription)
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Verified prescriptions ready to dispense</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Reference</th><th>Patient</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($prescriptions as $rx)<tr class="border-t"><td class="py-1">{{ $rx->reference }}</td><td>{{ $rx->patient_name }}</td><td>{{ $rx->status }}</td><td class="text-right"><button wire:click="selectPrescription({{ $rx->id }})" class="underline">Dispense</button></td></tr>@endforeach
</tbody></table>{{ $prescriptions->links() }}
</div>
@else
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Dispense {{ $prescription->reference }} — {{ $prescription->patient_name }}</h2>
<p class="text-sm text-slate-500">Branch: {{ $prescription->branch->name }}. Quantities are in base units and checked against remaining permitted quantities.</p>
<div class="mt-3 grid gap-3 md:grid-cols-2">
<label class="text-sm">Warehouse<select wire:model="warehouseId" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select…</option>@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }}</option>@endforeach</select></label>
</div>
@foreach($prescription->items as $item)
<div class="mt-3 grid gap-2 md:grid-cols-4">
<p class="text-sm"><strong>{{ $item->product->name }}</strong> {{ $item->strength }}<br><span class="text-slate-500">Prescribed {{ $item->quantity_prescribed }}, dispensed {{ $item->quantity_dispensed }}, remaining {{ $item->remaining() }}</span></p>
<label class="text-sm">Quantity<input type="number" step="0.0001" wire:model="quantities.{{ $item->id }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Batch (optional — FEFO otherwise)<select wire:model="batchIds.{{ $item->id }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="0">FEFO automatic</option>@foreach($item->product->batches as $b)<option value="{{ $b->id }}">{{ $b->batch_number }} (exp {{ $b->expiry_date?->toDateString() ?? '—' }}, {{ $b->effectiveStatus() }})</option>@endforeach</select></label>
<p class="text-sm text-slate-500">{{ $item->dosage_instructions }} {{ $item->frequency }} {{ $item->duration }}</p>
</div>
@endforeach
<div class="mt-4 grid gap-3 md:grid-cols-2">
<label class="text-sm">Payment method<select wire:model="paymentMethod" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="cash">Cash</option><option value="card">Card</option><option value="bank">Bank</option><option value="bkash">bKash</option><option value="nagad">Nagad</option></select></label>
<label class="text-sm">Payment amount (estimated total; cash over-tender is change)<input type="number" step="0.01" wire:model="paymentAmount" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
</div>
<button wire:click="dispense" class="mt-4 rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm text-white">Complete dispensing sale</button>
<button wire:click="$set('prescriptionId', null)" class="mt-4 rounded-lg border border-slate-300 px-4 py-2 text-sm">Back to list</button>
</div>
@endif
</div>
