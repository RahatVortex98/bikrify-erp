<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">New stock transfer</h2>
        <p class="mt-1 text-sm text-slate-500">Approval reserves stock at the source. Completion moves it and posts both ledger legs. Cancelling releases the reservation.</p>
        <form wire:submit.prevent="create" class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">From branch</label>
                <select wire:model="from_branch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($branches as $br)<option value="{{ $br->id }}">{{ $br->name }}</option>@endforeach</select>
            </div>
            <div><label class="text-sm font-medium">From warehouse</label>
                <select wire:model="from_warehouse_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }} ({{ $w->branch->name }})</option>@endforeach</select>
            </div>
            <div><label class="text-sm font-medium">To branch</label>
                <select wire:model="to_branch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($branches as $br)<option value="{{ $br->id }}">{{ $br->name }}</option>@endforeach</select>
            </div>
            <div><label class="text-sm font-medium">To warehouse</label>
                <select wire:model="to_warehouse_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }} ({{ $w->branch->name }})</option>@endforeach</select>
            </div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Notes</label><input wire:model="notes" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2">
                <div class="flex items-center justify-between"><p class="font-semibold">Lines</p><button type="button" wire:click="addLine" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Add line</button></div>
                @foreach($lines as $i => $line)
                    <div class="mt-2 flex flex-wrap gap-2">
                        <select wire:model="lines.{{ $i }}.product_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">Product</option>@foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select>
                        <select wire:model="lines.{{ $i }}.variant_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="0">Whole product</option>@foreach(($products->firstWhere('id', $line['product_id'])?->variants ?? []) as $v)<option value="{{ $v->id }}">{{ $v->name }}</option>@endforeach</select>
                        <select wire:model="lines.{{ $i }}.batch_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="0">No batch</option>@foreach($batches as $b)@if($b->product_id == $line['product_id'])<option value="{{ $b->id }}">{{ $b->batch_number }}</option>@endif @endforeach</select>
                        <input type="number" step="0.0001" wire:model="lines.{{ $i }}.quantity" placeholder="Quantity" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <button type="button" wire:click="removeLine({{ $i }})" class="text-sm text-red-600 underline">Remove</button>
                    </div>
                @endforeach
            </div>
            <div class="sm:col-span-2"><button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Create draft transfer</button></div>
        </form>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Transfers</h2>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Reference</th><th>Route</th><th>Status</th><th>Lines</th><th></th></tr></thead>
            <tbody>
            @forelse($transfers as $t)
                <tr class="border-t border-slate-100">
                    <td class="py-2 font-medium">{{ $t->reference }}</td>
                    <td>{{ $t->fromBranch->name }} / {{ $t->fromWarehouse->name }} → {{ $t->toBranch->name }} / {{ $t->toWarehouse->name }}</td>
                    <td>{{ $t->status }}</td>
                    <td>
                        @foreach($t->items as $item)
                            <span class="block">{{ $item->product->name }}{{ $item->variant ? ' ('.$item->variant->name.')' : '' }}{{ $item->batch ? ' ['.$item->batch->batch_number.']' : '' }}: {{ $item->quantity }}</span>
                        @endforeach
                    </td>
                    <td class="text-right whitespace-nowrap">
                        @if($t->status === 'draft')<button wire:click="approve({{ $t->id }})" class="text-slate-600 underline">Approve</button>@endif
                        @if($t->status === 'in_transit')<button wire:click="complete({{ $t->id }})" class="text-slate-600 underline">Complete</button>@endif
                        @if(in_array($t->status, ['draft', 'in_transit']))<button wire:click="cancel({{ $t->id }})" wire:confirm="Cancel this transfer?" class="ml-2 text-red-600 underline">Cancel</button>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-4 text-slate-500">No transfers yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $transfers->links() }}</div>
    </div>
</div>
