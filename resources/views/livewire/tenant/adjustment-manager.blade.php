<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">New stock adjustment</h2>
        <p class="mt-1 text-sm text-slate-500">Drafts post nothing. Approving posts signed movements to the ledger — history is corrected by new movements, never by editing old ones.</p>
        <form wire:submit.prevent="create" class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Branch</label>
                <select wire:model="branch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($branches as $br)<option value="{{ $br->id }}">{{ $br->name }}</option>@endforeach</select>
            </div>
            <div><label class="text-sm font-medium">Warehouse</label>
                <select wire:model="warehouse_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }} ({{ $w->branch->name }})</option>@endforeach</select>
            </div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Reason</label><input wire:model="reason" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2">
                <div class="flex items-center justify-between"><p class="font-semibold">Lines (use negative quantities to remove stock)</p><button type="button" wire:click="addLine" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Add line</button></div>
                @foreach($lines as $i => $line)
                    <div class="mt-2 flex flex-wrap gap-2">
                        <select wire:model="lines.{{ $i }}.product_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">Product</option>@foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select>
                        <select wire:model="lines.{{ $i }}.variant_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="0">Whole product</option>@foreach(($products->firstWhere('id', $line['product_id'])?->variants ?? []) as $v)<option value="{{ $v->id }}">{{ $v->name }}</option>@endforeach</select>
                        <input type="number" step="0.0001" wire:model="lines.{{ $i }}.quantity_change" placeholder="Qty change (+/-)" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <input type="number" step="0.0001" wire:model="lines.{{ $i }}.unit_cost" placeholder="Unit cost (for increases)" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <button type="button" wire:click="removeLine({{ $i }})" class="text-sm text-red-600 underline">Remove</button>
                    </div>
                @endforeach
            </div>
            <div class="sm:col-span-2"><button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Create draft adjustment</button></div>
        </form>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Adjustments</h2>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Reference</th><th>Location</th><th>Status</th><th>Lines</th><th></th></tr></thead>
            <tbody>
            @forelse($adjustments as $a)
                <tr class="border-t border-slate-100">
                    <td class="py-2 font-medium">{{ $a->reference }}</td>
                    <td>{{ $a->branch->name }} / {{ $a->warehouse->name }}</td>
                    <td>{{ $a->status }}</td>
                    <td>
                        @foreach($a->items as $item)
                            <span class="block">{{ $item->product->name }}{{ $item->variant ? ' ('.$item->variant->name.')' : '' }}: {{ $item->quantity_change > 0 ? '+' : '' }}{{ $item->quantity_change }}</span>
                        @endforeach
                    </td>
                    <td class="text-right whitespace-nowrap">
                        @if($a->status === 'draft')<button wire:click="approve({{ $a->id }})" class="text-slate-600 underline">Approve &amp; post</button><button wire:click="cancel({{ $a->id }})" wire:confirm="Cancel this adjustment?" class="ml-2 text-red-600 underline">Cancel</button>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-4 text-slate-500">No adjustments yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $adjustments->links() }}</div>
    </div>
</div>
