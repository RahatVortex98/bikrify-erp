<div>
@if($message)<p class="mb-3 rounded bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">New prescription</h2>
<div class="mt-3 grid gap-3 md:grid-cols-3">
<label class="text-sm">Branch<select wire:model="branchId" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select></label>
<label class="text-sm">Patient name<input wire:model="patientName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Patient contact<input wire:model="patientContact" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Prescribing professional<input wire:model="prescriberName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Prescription date<input type="date" wire:model="prescriptionDate" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Valid until<input type="date" wire:model="validUntil" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Notes<input wire:model="notes" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Attachment (private)<input type="file" wire:model="attachment" class="mt-1 w-full text-sm"></label>
</div>
<h3 class="mt-4 font-semibold text-sm">Medicines</h3>
@foreach($items as $i => $item)
<div class="mt-2 grid gap-2 md:grid-cols-6">
<select wire:model="items.{{ $i }}.product_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">Medicine…</option>@foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select>
<input type="number" step="0.0001" wire:model="items.{{ $i }}.quantity_prescribed" class="rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Qty">
<input wire:model="items.{{ $i }}.strength" class="rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Strength">
<input wire:model="items.{{ $i }}.dosage_instructions" class="rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Dosage">
<input wire:model="items.{{ $i }}.frequency" class="rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Frequency">
<input wire:model="items.{{ $i }}.duration" class="rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Duration">
</div>
@endforeach
<button wire:click="addItem" class="mt-2 rounded-lg border border-slate-300 px-3 py-1 text-sm">Add medicine</button>
<button wire:click="create" class="mt-2 rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm text-white">Create draft prescription</button>
@error('prescription')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
@error('items')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
<div class="mt-4 flex gap-3"><select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All statuses</option><option value="draft">Draft</option><option value="submitted">Submitted</option><option value="verified">Verified</option><option value="partially_dispensed">Partially dispensed</option><option value="fully_dispensed">Fully dispensed</option><option value="rejected">Rejected</option><option value="cancelled">Cancelled</option></select></div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Reference</th><th>Patient</th><th>Prescriber</th><th>Status</th><th>Valid until</th><th></th></tr></thead><tbody>
@foreach($prescriptions as $rx)<tr class="border-t"><td class="py-1">{{ $rx->reference }}</td><td>{{ $rx->patient_name }}</td><td>{{ $rx->prescriber_name }}</td><td>{{ $rx->status }}</td><td>{{ $rx->valid_until?->toDateString() ?? '—' }}</td>
<td class="text-right">
@if($rx->attachment_path)<a class="underline" href="{{ route('app.pharmacy.prescription.attachment', $rx) }}">Attachment</a>@endif
@if($rx->status === 'draft') <button wire:click="transition({{ $rx->id }}, 'submit')" class="underline">Submit</button>@endif
@if(in_array($rx->status, ['draft', 'submitted'])) <button wire:click="transition({{ $rx->id }}, 'verify')" class="underline">Verify</button> <button wire:click="transition({{ $rx->id }}, 'reject')" class="underline">Reject</button>@endif
@if($rx->status !== 'fully_dispensed' && $rx->status !== 'cancelled') <button wire:click="transition({{ $rx->id }}, 'cancel')" class="underline">Cancel</button>@endif
</td></tr>
<tr class="border-t text-slate-500"><td colspan="6" class="py-1">@foreach($rx->items as $it){{ $it->product->name }} {{ $it->strength }} — prescribed {{ $it->quantity_prescribed }}, dispensed {{ $it->quantity_dispensed }}; @endforeach</td></tr>
@endforeach
</tbody></table>{{ $prescriptions->links() }}
</div>
</div>
