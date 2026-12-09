<div>
@if($message)<p class="mb-3 rounded bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{{ $message }}</p>@endif
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">New production plan</h2><p class="text-sm text-slate-500">A plan never reserves or consumes stock.</p>
<div class="mt-3 flex flex-wrap gap-2"><select wire:model="productId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">Product</option>@foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select>
<input wire:model="plannedQuantity" type="number" step="0.0001" class="rounded-lg border border-slate-300 px-3 py-2"><select wire:model="branchId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">Branch</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
<select wire:model="warehouseId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">Warehouse</option>@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }}</option>@endforeach</select>
<input wire:model="requiredDate" type="date" class="rounded-lg border border-slate-300 px-3 py-2"><select wire:model="bomId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">Latest active BOM</option>@foreach($boms as $b)<option value="{{ $b->id }}">{{ $b->reference }} — {{ $b->product->name }} v{{ $b->version }}</option>@endforeach</select>
<button wire:click="create" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create plan</button></div>
@error('permission')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm mt-4"><h2 class="font-semibold">Plans</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th>Reference</th><th>Product</th><th>Qty</th><th>Required</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($plans as $plan)<tr class="border-t"><td class="py-1">{{ $plan->reference }}</td><td>{{ $plan->product->name }}</td><td>{{ (float) $plan->planned_quantity }}</td><td>{{ $plan->required_date?->toDateString() ?? '—' }}</td><td>{{ $plan->status }}</td>
<td class="space-x-2"><button wire:click="$set('selectedPlanId', {{ $plan->id }})" class="underline">MRP</button>@if($plan->status==='draft')<button wire:click="transition({{ $plan->id }}, 'submit')" class="underline">Submit</button>@endif @if(in_array($plan->status, ['draft','submitted']))<button wire:click="transition({{ $plan->id }}, 'approve')" class="underline">Approve</button>@endif @if($plan->status==='approved')<button wire:click="transition({{ $plan->id }}, 'release')" class="underline">Release</button>@endif</td></tr>@endforeach</tbody></table>
{{ $plans->links() }}</div>
@if($mrp)<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm mt-4"><h2 class="font-semibold">Material requirements (read-only)</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th>Material</th><th>Required</th><th>Available</th><th>Shortage</th><th>Suggested purchase</th></tr></thead><tbody>
@foreach($mrp as $row)<tr class="border-t"><td class="py-1">{{ $row['product']->name }}</td><td>{{ $row['required'] }}</td><td>{{ $row['available'] }}</td><td>{{ $row['shortage'] }}</td><td>{{ $row['suggested_purchase'] }}</td></tr>@endforeach</tbody></table>
@if($planned)<p class="mt-2 text-sm">Planned material cost: ৳{{ number_format((float) $planned['total'], 2) }} (৳{{ $planned['unit_cost'] }} / unit)</p>@endif</div>@endif
@error('mrp')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
</div>