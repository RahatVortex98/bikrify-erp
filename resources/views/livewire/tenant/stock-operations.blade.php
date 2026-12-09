<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Record stock movement</h2>
        <p class="mt-1 text-sm text-slate-500">Every movement writes to the stock ledger. Opening stock can be recorded once per product and location — later corrections use adjustments or counts.</p>
        <form wire:submit.prevent="submit" class="mt-4 grid gap-4 sm:grid-cols-3">
            <div>
                <label class="text-sm font-medium">Operation</label>
                <select wire:model.live="operation" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="in">Stock in</option>
                    <option value="out">Stock out</option>
                    <option value="opening">Opening stock</option>
                </select>
            </div>
            <div>
                <label class="text-sm font-medium">Kind</label>
                @if($operation === 'in')
                    <select wire:model="movementKind" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="purchase_in">Purchase / receipt</option><option value="return_in">Customer return</option></select>
                @elseif($operation === 'out')
                    <select wire:model="movementKind" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="sale_out">Sale / issue</option><option value="damage_out">Damage / write-off</option></select>
                @else
                    <p class="mt-2 text-sm text-slate-500">Opening balance</p>
                @endif
            </div>
            <div>
                <label class="text-sm font-medium">Branch *</label>
                <select wire:model.live="branch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Select branch</option>
                    @foreach($branches as $br)<option value="{{ $br->id }}">{{ $br->name }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="text-sm font-medium">Warehouse *</label>
                <select wire:model="warehouse_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Select warehouse</option>
                    @foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="text-sm font-medium">Product *</label>
                <select wire:model.live="product_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Select product</option>
                    @foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }}{{ $p->sku ? ' ('.$p->sku.')' : '' }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="text-sm font-medium">Variant</label>
                <select wire:model="variant_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="0">Whole product</option>
                    @foreach($variants as $v)<option value="{{ $v->id }}">{{ $v->name }}</option>@endforeach
                </select>
            </div>
            @if($product && $product->track_batch)
                <div>
                    <label class="text-sm font-medium">Batch</label>
                    <select wire:model="batch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                        <option value="0">{{ $operation === 'out' ? 'FEFO automatic (earliest expiry first)' : 'New batch (enter number below)' }}</option>
                        @foreach($batches as $b)<option value="{{ $b->id }}">{{ $b->batch_number }}{{ $b->expiry_date ? ' — exp '.$b->expiry_date->toDateString() : '' }}</option>@endforeach
                    </select>
                </div>
                @if($operation !== 'out' || $batch_id !== 0)
                    <div><label class="text-sm font-medium">Batch number</label><input wire:model="batch_number" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                    <div><label class="text-sm font-medium">Expiry date</label><input type="date" wire:model="expiry_date" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                    <div><label class="text-sm font-medium">Manufacture date</label><input type="date" wire:model="manufacture_date" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                @endif
            @endif
            <div><label class="text-sm font-medium">Quantity *</label><input type="number" step="0.0001" wire:model.live="quantity" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            @if($operation !== 'out')
                <div><label class="text-sm font-medium">Unit cost (BDT)</label><input type="number" step="0.0001" wire:model="unit_cost" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            @endif
            <div class="sm:col-span-3"><label class="text-sm font-medium">Reason / reference</label><input wire:model="reason" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            @if($product && $product->track_serial)
                <div class="sm:col-span-3">
                    <label class="text-sm font-medium">Serial numbers (one per line — one per unit)</label>
                    <textarea wire:model="serialsText" rows="4" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea>
                </div>
            @endif
            @if($available !== null)
                <p class="text-sm text-slate-600 sm:col-span-3">Available at this location: <strong>{{ $available }}</strong> {{ $product?->unitName() }}</p>
            @endif
            @if($fefoPreview)
                <div class="rounded-lg bg-sky-50 p-3 text-sm text-sky-900 sm:col-span-3">
                    <p class="font-semibold">FEFO allocation preview</p>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach($fefoPreview as $a)<li>{{ $a['quantity'] }} from batch #{{ $a['batch_id'] ?: 'unbatched' }} at ৳{{ number_format($a['unit_cost'], 2) }}</li>@endforeach
                    </ul>
                </div>
            @endif
            @if($fefoError)
                <p class="text-sm text-red-700 sm:col-span-3">{{ $fefoError }}</p>
            @endif
            <div class="sm:col-span-3">
                <button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Record movement</button>
            </div>
        </form>
    </div>
</div>
