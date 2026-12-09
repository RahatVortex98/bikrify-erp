<div>
@if($message)<p class="mb-3 rounded bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Medicine details</h2>
<p class="text-sm text-slate-500">Select a product, then save its medicine metadata. The product itself (price, stock, barcode) is unchanged.</p>
<div class="mt-3 grid gap-3 md:grid-cols-3">
<label class="text-sm">Product<select wire:model="productId" wire:change="$refresh" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select…</option>@foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }} ({{ $p->sku }})</option>@endforeach</select></label>
<label class="text-sm">Generic name<input wire:model="genericName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Strength<input wire:model="strength" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="500mg"></label>
<label class="text-sm">Dosage form<select wire:model="dosageForm" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">—</option>@foreach($dosageForms as $f)<option value="{{ $f }}">{{ $f }}</option>@endforeach</select></label>
<label class="text-sm">Manufacturer<input wire:model="manufacturer" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Pharmaceutical category<input wire:model="pharmaCategory" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Registration number<input wire:model="registrationNumber" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Pack size<input type="number" step="0.0001" wire:model="packSize" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="e.g. 10"></label>
<label class="text-sm">Pack unit<select wire:model="packUnitId" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">—</option>@foreach($units as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach</select></label>
<label class="text-sm">Storage instructions<input wire:model="storageInstructions" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="requiresPrescription"> Prescription required</label>
<label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="temperatureSensitive"> Temperature sensitive</label>
</div>
<button wire:click="selectProduct({{ $productId ?? 0 }})" class="mt-3 rounded-lg border border-slate-300 px-4 py-2 text-sm">Load selected product</button>
<button wire:click="save" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm text-white">Save medicine details</button>
@error('dosage_form')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
@error('pack_unit_id')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Product</th><th>Generic</th><th>Strength</th><th>Form</th><th>Rx</th></tr></thead><tbody>
@foreach($products as $p)<tr class="border-t"><td class="py-1">{{ $p->name }}</td><td>{{ $p->generic_name ?? '—' }}</td><td>{{ $p->strength ?? '—' }}</td><td>{{ $p->dosage_form ?? '—' }}</td><td>{{ $p->requires_prescription ? 'Yes' : 'No' }}</td></tr>@endforeach
</tbody></table>{{ $products->links() }}
</div>
</div>
