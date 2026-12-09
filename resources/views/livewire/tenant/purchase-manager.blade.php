<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-4 flex flex-wrap gap-2">
        <input wire:model.live.debounce.300ms="search" placeholder="Search reference or supplier" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All statuses</option>
            @foreach(['draft' => 'Draft', 'ordered' => 'Ordered', 'partially_received' => 'Partially received', 'received' => 'Received', 'cancelled' => 'Cancelled'] as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach
        </select>
        <select wire:model.live="supplierFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All suppliers</option>
            @foreach($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
        </select>
        <button type="button" wire:click="newPurchase" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">New purchase order</button>
    </div>

    @if($showForm)
    <div class="mb-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">{{ $editingId ? 'Edit draft purchase order' : 'New purchase order' }}</h2>
        <form wire:submit.prevent="savePurchase" class="mt-4 grid gap-4 sm:grid-cols-3">
            <div><label class="text-sm font-medium">Supplier *</label><select wire:model="supplier_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select supplier</option>@foreach($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
            <div><label class="text-sm font-medium">Branch *</label><select wire:model="branch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select branch</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select></div>
            <div><label class="text-sm font-medium">Warehouse *</label><select wire:model="warehouse_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select warehouse</option>@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }}</option>@endforeach</select></div>
            <div><label class="text-sm font-medium">Reference (blank = auto)</label><input wire:model="reference" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Order date *</label><input type="date" wire:model="order_date" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Expected date</label><input type="date" wire:model="expected_date" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-3"><label class="text-sm font-medium">Notes</label><textarea wire:model="notes" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
        </form>
        <div class="mt-4">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th class="py-2">Product</th><th>Variant</th><th>Qty</th><th>Unit cost</th><th>Discount</th><th>Tax %</th><th>Line total</th><th></th></tr></thead>
                <tbody>
                @foreach($lines as $i => $line)
                    @php $prod = $products->find($line['product_id']); $gross = (float)$line['quantity'] * (float)$line['unit_cost']; $net = $gross - (float)$line['discount_amount']; $lt = $net + round($net * (float)$line['tax_percent'] / 100, 2); @endphp
                    <tr class="border-t border-slate-100">
                        <td class="py-2 pr-2"><select wire:model="lines.{{ $i }}.product_id" class="w-full rounded-lg border border-slate-300 px-2 py-1.5"><option value="">Select product</option>@foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }} ({{ $p->sku }})</option>@endforeach</select></td>
                        <td class="pr-2"><select wire:model="lines.{{ $i }}.variant_id" class="w-full rounded-lg border border-slate-300 px-2 py-1.5"><option value="0">No variant</option>@if($prod)@foreach($prod->variants as $v)<option value="{{ $v->id }}">{{ $v->name }}</option>@endforeach@endif</select></td>
                        <td class="pr-2"><input type="number" step="0.0001" min="0" wire:model="lines.{{ $i }}.quantity" class="w-20 rounded-lg border border-slate-300 px-2 py-1.5"></td>
                        <td class="pr-2"><input type="number" step="0.0001" min="0" wire:model="lines.{{ $i }}.unit_cost" class="w-24 rounded-lg border border-slate-300 px-2 py-1.5"></td>
                        <td class="pr-2"><input type="number" step="0.01" min="0" wire:model="lines.{{ $i }}.discount_amount" class="w-20 rounded-lg border border-slate-300 px-2 py-1.5"></td>
                        <td class="pr-2"><input type="number" step="0.01" min="0" max="100" wire:model="lines.{{ $i }}.tax_percent" class="w-16 rounded-lg border border-slate-300 px-2 py-1.5"></td>
                        <td class="font-medium">৳{{ number_format($lt, 2) }}</td>
                        <td><button type="button" wire:click="removeLine({{ $i }})" class="text-sm text-red-600 underline">Remove</button></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <button type="button" wire:click="addLine" class="mt-2 text-sm underline">+ Add line</button>
        </div>
        <div class="mt-4 flex gap-2">
            <button wire:click="savePurchase" class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">{{ $editingId ? 'Save changes' : 'Create draft order' }}</button>
            <button type="button" wire:click="resetFormState" class="rounded-lg border border-slate-300 px-4 py-2.5">Cancel</button>
        </div>
    </div>
    @endif

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Reference</th><th>Supplier</th><th>Branch</th><th>Order date</th><th class="text-right">Total</th><th class="text-right">Due</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse($purchases as $p)
                <tr class="border-t border-slate-100">
                    <td class="py-2 font-medium">{{ $p->reference }}</td>
                    <td>{{ $p->supplier->name }}</td>
                    <td>{{ $p->branch->name }}</td>
                    <td>{{ $p->order_date->toDateString() }}</td>
                    <td class="text-right">৳{{ number_format((float) $p->grand_total, 2) }}</td>
                    <td class="text-right">৳{{ number_format($p->dueAmount(), 2) }}</td>
                    <td>{{ $p->status }}</td>
                    <td class="text-right"><button wire:click="selectPurchase({{ $p->id }})" class="text-sm underline">{{ $selectedId === $p->id ? 'Hide' : 'Details' }}</button></td>
                </tr>
            @empty
                <tr><td colspan="8" class="py-4 text-slate-500">No purchase orders yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $purchases->links() }}</div>
    </div>

    @if($selected)
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center gap-3">
            <h2 class="font-semibold">{{ $selected->reference }} — {{ $selected->supplier->name }}</h2>
            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium">{{ $selected->status }}</span>
            <span class="text-sm text-slate-500">Due: <strong>৳{{ number_format($selected->dueAmount(), 2) }}</strong> · Paid ৳{{ number_format((float) $selected->paid_amount, 2) }} · Returned ৳{{ number_format((float) $selected->returned_total, 2) }}</span>
            <div class="ml-auto flex gap-2">
                @if($selected->status === 'draft')
                    <button wire:click="editPurchase({{ $selected->id }})" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Edit</button>
                    <button wire:click="placeOrder({{ $selected->id }})" class="rounded-lg bg-[#0F1E3A] px-3 py-1.5 text-sm font-semibold text-white">Place order</button>
                    <button wire:click="deleteOrder({{ $selected->id }})" wire:confirm="Delete this draft order?" class="rounded-lg border border-red-200 px-3 py-1.5 text-sm text-red-600">Delete</button>
                @endif
                @if(in_array($selected->status, ['draft', 'ordered']))
                    <button wire:click="cancelOrder({{ $selected->id }})" wire:confirm="Cancel this purchase order?" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Cancel</button>
                @endif
            </div>
        </div>

        <table class="mt-4 w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Product</th><th>Variant</th><th>Ordered</th><th>Received</th><th>Returned</th><th>Unit cost</th><th class="text-right">Line total</th></tr></thead>
            <tbody>
            @foreach($selected->items as $item)
                <tr class="border-t border-slate-100">
                    <td class="py-2">{{ $item->product->name }}</td>
                    <td>{{ $item->variant?->name ?? '—' }}</td>
                    <td>{{ $item->quantity }}</td><td>{{ $item->received_quantity }}</td><td>{{ $item->returned_quantity }}</td>
                    <td>৳{{ number_format((float) $item->unit_cost, 2) }}</td>
                    <td class="text-right">৳{{ number_format((float) $item->line_total, 2) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>

        @if($selected->isReceivable())
        <div class="mt-5 border-t border-slate-100 pt-4">
            <h3 class="font-semibold">Receive goods</h3>
            <p class="text-sm text-slate-500">Received stock posts to the inventory ledger at {{ $selected->branch->name }} / {{ $selected->warehouse->name }}. Batch-tracked products need a batch number; serial-tracked products need one serial per unit.</p>
            @foreach($selected->items as $item)
                @if($item->remainingQuantity() > 0)
                <div class="mt-3 grid gap-3 rounded-lg border border-slate-100 p-3 sm:grid-cols-6">
                    <div class="sm:col-span-2"><strong class="text-sm">{{ $item->product->name }}</strong><div class="text-xs text-slate-500">Remaining: {{ $item->remainingQuantity() }}</div></div>
                    <div><label class="text-xs font-medium">Qty</label><input type="number" step="0.0001" min="0" wire:model="receiveLines.{{ $item->id }}.quantity" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></div>
                    @if($item->product->track_batch)
                        <div><label class="text-xs font-medium">Existing batch</label><select wire:model="receiveLines.{{ $item->id }}.batch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"><option value="0">New batch…</option>@foreach($batches[$item->product_id] ?? [] as $b)<option value="{{ $b->id }}">{{ $b->batch_number }}@if($b->expiry_date) (exp {{ $b->expiry_date->toDateString() }})@endif</option>@endforeach</select></div>
                        <div><label class="text-xs font-medium">New batch no.</label><input wire:model="receiveLines.{{ $item->id }}.batch_number" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></div>
                        <div><label class="text-xs font-medium">Expiry date</label><input type="date" wire:model="receiveLines.{{ $item->id }}.expiry_date" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></div>
                    @endif
                    @if($item->product->track_serial)
                        <div class="sm:col-span-3"><label class="text-xs font-medium">Serial numbers (one per line)</label><textarea wire:model="receiveLines.{{ $item->id }}.serials" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></textarea></div>
                    @endif
                </div>
                @endif
            @endforeach
            <button wire:click="submitReceive" class="mt-3 rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Receive goods</button>
        </div>
        @endif

        @if(in_array($selected->status, ['partially_received', 'received']))
        <div class="mt-5 border-t border-slate-100 pt-4">
            <h3 class="font-semibold">Return goods to supplier</h3>
            @foreach($selected->items as $item)
                @if($item->returnableQuantity() > 0)
                <div class="mt-3 grid gap-3 rounded-lg border border-slate-100 p-3 sm:grid-cols-5">
                    <div><strong class="text-sm">{{ $item->product->name }}</strong><div class="text-xs text-slate-500">Returnable: {{ $item->returnableQuantity() }}</div></div>
                    <div><label class="text-xs font-medium">Qty</label><input type="number" step="0.0001" min="0" wire:model="returnLines.{{ $item->id }}.quantity" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></div>
                    @if($item->product->track_batch)
                        <div><label class="text-xs font-medium">Batch (blank = FEFO)</label><select wire:model="returnLines.{{ $item->id }}.batch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"><option value="0">FEFO allocation</option>@foreach($batches[$item->product_id] ?? [] as $b)<option value="{{ $b->id }}">{{ $b->batch_number }}@if($b->expiry_date) (exp {{ $b->expiry_date->toDateString() }})@endif</option>@endforeach</select></div>
                    @endif
                    @if($item->product->track_serial)
                        <div class="sm:col-span-2"><label class="text-xs font-medium">Serial numbers (one per line)</label><textarea wire:model="returnLines.{{ $item->id }}.serials" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></textarea></div>
                    @endif
                </div>
                @endif
            @endforeach
            <div class="mt-3"><label class="text-sm font-medium">Reason</label><input wire:model="returnReason" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <button wire:click="submitReturn" class="mt-3 rounded-lg border border-slate-300 px-5 py-2.5 font-semibold">Post return</button>
        </div>
        @endif

        @if($selected->status !== 'cancelled')
        <div class="mt-5 border-t border-slate-100 pt-4">
            <h3 class="font-semibold">Record payment</h3>
            <div class="mt-3 grid gap-3 sm:grid-cols-5">
                <div><label class="text-xs font-medium">Amount (৳) *</label><input type="number" step="0.01" min="0" wire:model="payAmount" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></div>
                <div><label class="text-xs font-medium">Method</label><select wire:model="payMethod" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5">@foreach(['cash' => 'Cash', 'bank' => 'Bank transfer', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'card' => 'Card', 'other' => 'Other'] as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach</select></div>
                <div><label class="text-xs font-medium">Date</label><input type="date" wire:model="payDate" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></div>
                <div><label class="text-xs font-medium">Reference</label><input wire:model="payReference" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></div>
                <div><label class="text-xs font-medium">Notes</label><input wire:model="payNotes" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5"></div>
            </div>
            <button wire:click="submitPayment" class="mt-3 rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Record payment</button>
        </div>
        @endif

        <div class="mt-5 grid gap-4 text-sm lg:grid-cols-3">
            <div><h4 class="font-semibold">Goods receipts</h4><ul class="mt-2 space-y-1">@forelse($selected->receipts as $r)<li>{{ $r->receipt_no }} — {{ $r->received_at?->toDateTimeString() }} ({{ $r->items->sum('quantity') }} units)</li>@empty<li class="text-slate-500">None yet.</li>@endforelse</ul></div>
            <div><h4 class="font-semibold">Returns</h4><ul class="mt-2 space-y-1">@forelse($selected->returns as $r)<li>{{ $r->return_no }} — ৳{{ number_format((float) $r->total_value, 2) }} ({{ $r->reason ?? 'no reason' }})</li>@empty<li class="text-slate-500">None yet.</li>@endforelse</ul></div>
            <div><h4 class="font-semibold">Payments</h4><ul class="mt-2 space-y-1">@forelse($selected->payments as $p)<li>৳{{ number_format((float) $p->amount, 2) }} — {{ $p->payment_method }} ({{ $p->paid_at->toDateString() }})</li>@empty<li class="text-slate-500">None yet.</li>@endforelse</ul></div>
        </div>
    </div>
    @endif
</div>
