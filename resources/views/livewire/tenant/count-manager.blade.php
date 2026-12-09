<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">New stock count</h2>
        <p class="mt-1 text-sm text-slate-500">Creating a count snapshots system quantities. Completing it posts only the variances as new count movements.</p>
        <form wire:submit.prevent="create" class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Branch</label>
                <select wire:model="branch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($branches as $br)<option value="{{ $br->id }}">{{ $br->name }}</option>@endforeach</select>
            </div>
            <div><label class="text-sm font-medium">Warehouse</label>
                <select wire:model="warehouse_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }} ({{ $w->branch->name }})</option>@endforeach</select>
            </div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Notes</label><input wire:model="notes" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2">
                <div class="flex items-center justify-between"><p class="font-semibold">Lines to count</p><button type="button" wire:click="addLine" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Add line</button></div>
                @foreach($lines as $i => $line)
                    <div class="mt-2 flex flex-wrap gap-2">
                        <select wire:model="lines.{{ $i }}.product_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">Product</option>@foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select>
                        <select wire:model="lines.{{ $i }}.variant_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="0">Whole product</option>@foreach(($products->firstWhere('id', $line['product_id'])?->variants ?? []) as $v)<option value="{{ $v->id }}">{{ $v->name }}</option>@endforeach</select>
                        <button type="button" wire:click="removeLine({{ $i }})" class="text-sm text-red-600 underline">Remove</button>
                    </div>
                @endforeach
            </div>
            <div class="sm:col-span-2"><button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Create count</button></div>
        </form>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Counts</h2>
        @forelse($counts as $c)
            <div class="mt-4 border-t border-slate-100 pt-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p><strong>{{ $c->reference }}</strong> — {{ $c->branch->name }} / {{ $c->warehouse->name }} — {{ $c->status }}</p>
                    @if($c->status === 'draft')
                        <div class="flex gap-2">
                            <button wire:click="complete({{ $c->id }})" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Complete &amp; reconcile</button>
                            <button wire:click="cancel({{ $c->id }})" wire:confirm="Cancel this count?" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Cancel</button>
                        </div>
                    @endif
                </div>
                <table class="mt-2 w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th class="py-1">Product</th><th>System qty</th><th>Counted qty</th><th>Variance</th></tr></thead>
                    <tbody>
                    @foreach($c->items as $item)
                        <tr class="border-t border-slate-50">
                            <td class="py-1 font-medium">{{ $item->product->name }}{{ $item->variant ? ' ('.$item->variant->name.')' : '' }}{{ $item->batch ? ' ['.$item->batch->batch_number.']' : '' }}</td>
                            <td>{{ $item->system_quantity }}</td>
                            <td>
                                @if($c->status === 'draft')
                                    <input type="number" step="0.0001" wire:model="counted.{{ $item->id }}" class="rounded-lg border border-slate-300 px-2 py-1 text-sm">
                                @else
                                    {{ $item->counted_quantity }}
                                @endif
                            </td>
                            <td>{{ $item->variance() !== null ? $item->variance() : '—' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @empty
            <p class="mt-3 text-sm text-slate-500">No counts yet.</p>
        @endforelse
        <div class="mt-4">{{ $counts->links() }}</div>
    </div>
</div>
