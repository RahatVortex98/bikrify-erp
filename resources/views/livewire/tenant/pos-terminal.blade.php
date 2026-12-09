<div x-data="{ focusSearch() { document.getElementById('pos-search').focus() } }"
     x-on:keydown.window="if ($event.key === '/' && !['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName)) { $event.preventDefault(); focusSearch() }">
    <div class="flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-bold">Point of Sale</h1>
        <span class="text-xs text-slate-500">Press <kbd class="rounded border border-slate-300 bg-white px-1">/</kbd> to focus search. Scan a barcode and press Enter to add it.</span>
        @if($negativeStockAllowed)
            <span class="rounded-full bg-amber-100 px-2 py-1 text-xs font-medium text-amber-800">Negative stock allowed by tenant setting</span>
        @endif
    </div>

    @if($message)
        <p class="mt-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>
    @endif
    @if($notice)
        <p class="mt-3 rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800">{{ $notice }}</p>
    @endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <div class="mt-4 grid gap-4 lg:grid-cols-5">
        {{-- Product search --}}
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm lg:col-span-3">
            <div class="flex flex-wrap gap-2">
                <select wire:model.live="branch_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    @foreach($this->branches() as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                </select>
                <select wire:model.live="warehouse_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    @foreach($this->warehouses() as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach
                </select>
                <div class="relative min-w-52 flex-1">
                    <input id="pos-search" type="text" wire:model.live.debounce.300ms="search" wire:keydown.enter="scanBarcode"
                           placeholder="Search name, SKU or scan barcode…" autocomplete="off"
                           class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    @if($customerResults !== [])
                        <div class="absolute z-20 mt-1 w-full rounded-lg border border-slate-200 bg-white shadow-lg">
                            @foreach($customerResults as $c)
                                <button type="button" wire:click="selectCustomer({{ $c['id'] }})" class="block w-full px-3 py-2 text-left text-sm hover:bg-slate-50">
                                    {{ $c['name'] }} <span class="text-slate-400">{{ $c['phone'] ?? '' }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <input type="text" wire:model.live.debounce.300ms="customerSearch" placeholder="Find customer by name, phone or code…"
                       class="min-w-52 flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                @if($customer_id)
                    <span class="rounded-full bg-emerald-100 px-2 py-1 text-xs font-medium text-emerald-800">{{ $customerName }}</span>
                    <button type="button" wire:click="clearCustomer" class="text-xs text-slate-500 underline">Walk-in instead</button>
                @else
                    <span class="rounded-full bg-slate-100 px-2 py-1 text-xs text-slate-600">Walk-in customer</span>
                @endif
            </div>

            @if($results !== [])
                <div class="mt-4 grid gap-2 sm:grid-cols-2">
                    @foreach($results as $result)
                        <button type="button" wire:click="addProduct({{ $result['id'] }})"
                                class="flex gap-3 rounded-lg border border-slate-200 p-3 text-left hover:border-[#0F1E3A] hover:bg-slate-50">
                            @if($result['image_url'])
                                <img src="{{ $result['image_url'] }}" alt="" class="h-12 w-12 rounded object-cover">
                            @else
                                <span class="flex h-12 w-12 items-center justify-center rounded bg-slate-100 text-lg text-slate-400">▣</span>
                            @endif
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-medium">{{ $result['name'] }}</span>
                                <span class="block text-xs text-slate-500">{{ $result['sku'] }} · ৳{{ number_format($result['price'], 2) }} / {{ $result['unit'] }}</span>
                                <span class="block text-xs {{ $result['available'] > 0 ? 'text-emerald-700' : 'text-red-600' }}">Available: {{ $result['available'] }}</span>
                                @if($result['variants'] !== [])
                                    <span class="block text-xs text-slate-400">{{ count($result['variants']) }} variants — choose in cart</span>
                                @endif
                            </span>
                        </button>
                    @endforeach
                </div>
            @elseif(strlen(trim($search)) >= 2)
                <p class="mt-4 text-sm text-slate-500">No products match “{{ $search }}”.</p>
            @else
                <p class="mt-4 text-sm text-slate-500">Search or scan to add products to the cart.</p>
            @endif

            @if($heldSales !== [])
                <div class="mt-5 border-t border-slate-100 pt-3">
                    <h2 class="text-sm font-semibold">Held carts</h2>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach($heldSales as $held)
                            <li class="flex items-center justify-between gap-2">
                                <span>{{ $held['invoice_no'] }} · {{ $held['customer'] }} · ৳{{ number_format($held['total'], 2) }} · {{ $held['created'] }}</span>
                                <span class="flex gap-2">
                                    <button type="button" wire:click="resumeHeld({{ $held['id'] }})" class="text-[#0F1E3A] underline">Resume</button>
                                    <button type="button" wire:click="discardHeld({{ $held['id'] }})" wire:confirm="Discard this held cart and release its reservations?" class="text-red-600 underline">Discard</button>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        {{-- Cart --}}
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm lg:col-span-2">
            <div class="flex items-center justify-between">
                <h2 class="font-semibold">Cart @if($heldSaleId)<span class="text-xs text-amber-700">(held cart)</span>@endif</h2>
                <button type="button" wire:click="newSale" class="text-xs text-slate-500 underline">New sale</button>
            </div>

            @if($lines === [])
                <p class="mt-3 text-sm text-slate-500">The cart is empty.</p>
            @else
                <div class="mt-3 space-y-3">
                    @foreach($lines as $i => $line)
                        <div class="rounded-lg border border-slate-200 p-3" wire:key="line-{{ $line['key'] }}">
                            <div class="flex items-start justify-between gap-2">
                                <div class="flex gap-2">
                                    @if($line['image_url'])<img src="{{ $line['image_url'] }}" alt="" class="h-10 w-10 rounded object-cover">@endif
                                    <div>
                                        <p class="text-sm font-medium">{{ $line['name'] }}</p>
                                        <p class="text-xs text-slate-500">{{ $line['sku'] }} · available {{ $line['available'] }}</p>
                                        @if($line['is_perishable'])<p class="text-xs text-amber-700">Perishable — batch/FEFO applies</p>@endif
                                    </div>
                                </div>
                                <button type="button" wire:click="removeLine('{{ $line['key'] }}')" class="text-red-600" aria-label="Remove line">×</button>
                            </div>
                            <div class="mt-2 grid grid-cols-3 gap-2 text-sm">
                                @if($line['variants'] !== [])
                                    <select wire:change="changeVariant('{{ $line['key'] }}', $event.target.value)" class="rounded-lg border border-slate-300 px-2 py-1.5">
                                        <option value="0">Standard</option>
                                        @foreach($line['variants'] as $variant)
                                            <option value="{{ $variant['id'] }}" @selected((int) $line['variant_id'] === $variant['id'])>{{ $variant['name'] }}</option>
                                        @endforeach
                                    </select>
                                @endif
                                <select wire:model="lines.{{ $i }}.unit_id" class="rounded-lg border border-slate-300 px-2 py-1.5">
                                    @foreach($line['units'] as $unit)<option value="{{ $unit['id'] }}">{{ $unit['name'] }}</option>@endforeach
                                </select>
                                <input type="number" step="any" min="0" wire:model="lines.{{ $i }}.quantity" placeholder="Qty"
                                       class="rounded-lg border border-slate-300 px-2 py-1.5" aria-label="Quantity">
                                <input type="number" step="any" min="0" wire:model="lines.{{ $i }}.discount" placeholder="Discount ৳"
                                       class="rounded-lg border border-slate-300 px-2 py-1.5" aria-label="Line discount">
                                <input type="number" step="any" min="0" max="100" wire:model="lines.{{ $i }}.tax" placeholder="Tax %"
                                       class="rounded-lg border border-slate-300 px-2 py-1.5" aria-label="Tax percent">
                                @if($line['track_batch'])
                                    <select wire:model="lines.{{ $i }}.batch_id" class="rounded-lg border border-slate-300 px-2 py-1.5">
                                        <option value="0">Auto (FEFO)</option>
                                        @foreach($line['batches'] as $batch)<option value="{{ $batch['id'] }}">{{ $batch['number'] }}@if($batch['expiry']) · exp {{ $batch['expiry'] }}@endif</option>@endforeach
                                    </select>
                                @endif
                            </div>
                            @if($line['track_serial'])
                                <input type="text" wire:model="lines.{{ $i }}.serials" placeholder="Serial numbers, comma separated — one per unit"
                                       class="mt-2 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm">
                            @endif
                            @if($line['requires_prescription'])
                                <input type="text" wire:model="lines.{{ $i }}.prescription_ref" placeholder="Prescription reference @if($prescriptionRequired) (required) @endif"
                                       class="mt-2 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm">
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="mt-4 space-y-1 border-t border-slate-100 pt-3 text-sm">
                <p class="flex justify-between"><span>Subtotal</span><span>৳{{ number_format($totals['subtotal'], 2) }}</span></p>
                <p class="flex justify-between"><span>Discount</span><span>− ৳{{ number_format($totals['discount_total'], 2) }}</span></p>
                <p class="flex justify-between"><span>Tax</span><span>৳{{ number_format($totals['tax_total'], 2) }}</span></p>
                <p class="flex justify-between text-base font-bold"><span>Total</span><span>৳{{ number_format($totals['grand_total'], 2) }}</span></p>
                @if($previewError)<p class="text-red-600">{{ $previewError }}</p>@endif
            </div>

            <div class="mt-3 flex gap-2">
                <input type="number" step="any" min="0" wire:model="invoiceDiscount" placeholder="Invoice discount ৳"
                       class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" aria-label="Invoice discount">
                <input type="text" wire:model="notes" placeholder="Notes (optional)"
                       class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>

            <div class="mt-4">
                <h3 class="text-sm font-semibold">Payments</h3>
                @if($customer_id === null)
                    <p class="mt-1 text-xs text-slate-500">Walk-in sales must be paid in full.</p>
                @endif
                <div class="mt-2 space-y-2">
                    @foreach($payments as $i => $payment)
                        <div class="flex gap-2">
                            <select wire:model="payments.{{ $i }}.method" class="rounded-lg border border-slate-300 px-2 py-2 text-sm">
                                <option value="cash">Cash</option><option value="card">Card</option>
                                <option value="bank">Bank transfer</option><option value="bkash">bKash</option>
                                <option value="nagad">Nagad</option><option value="store_credit">Store credit</option>
                                <option value="other">Other</option>
                            </select>
                            <input type="number" step="any" min="0" wire:model="payments.{{ $i }}.amount" placeholder="Amount ৳"
                                   class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @if(count($payments) > 1)
                                <button type="button" wire:click="removePaymentRow({{ $i }})" class="text-red-600">×</button>
                            @endif
                        </div>
                    @endforeach
                </div>
                <button type="button" wire:click="addPaymentRow" class="mt-2 text-sm text-[#0F1E3A] underline">+ Split payment</button>
                <p class="mt-1 text-xs text-slate-500">Payments are recorded manually — no payment gateway is connected. Cash over-tender is returned as change.</p>
            </div>

            <div class="mt-4 grid grid-cols-3 gap-2">
                <button type="button" wire:click="holdCart" @disabled($lines === []) class="rounded-lg border border-slate-300 px-3 py-2 text-sm disabled:opacity-50">Hold</button>
                <button type="button" wire:click="saveDraft" @disabled($lines === []) class="rounded-lg border border-slate-300 px-3 py-2 text-sm disabled:opacity-50">Draft</button>
                <button type="button" wire:click="checkout" @disabled($lines === [] || $previewError) wire:loading.attr="disabled"
                        class="rounded-lg bg-[#0F1E3A] px-3 py-2 text-sm font-medium text-white disabled:opacity-50">Charge ৳{{ number_format($totals['grand_total'], 2) }}</button>
            </div>
        </div>
    </div>

    @if($receipt)
        <div id="pos-receipt" class="mx-auto mt-6 max-w-md rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="text-center">
                <p class="font-bold">{{ $receiptSettings['header'] }}</p>
                <p class="text-xs text-slate-500">{{ $receipt->branch?->name }} · {{ $receipt->sold_at?->format('d M Y, h:i A') }}</p>
                <p class="text-xs text-slate-500">Invoice {{ $receipt->invoice_no }}</p>
            </div>
            <div class="mt-3 space-y-1 text-sm">
                @foreach($receipt->items as $item)
                    <p class="flex justify-between"><span>{{ $item->product?->name }} × {{ $item->quantity }} {{ $item->unit_name }}</span><span>৳{{ number_format($item->line_total, 2) }}</span></p>
                @endforeach
            </div>
            <div class="mt-3 space-y-1 border-t border-dashed border-slate-300 pt-3 text-sm">
                <p class="flex justify-between"><span>Subtotal</span><span>৳{{ number_format($receipt->subtotal, 2) }}</span></p>
                <p class="flex justify-between"><span>Discount</span><span>− ৳{{ number_format($receipt->discount_total, 2) }}</span></p>
                <p class="flex justify-between"><span>Tax</span><span>৳{{ number_format($receipt->tax_total, 2) }}</span></p>
                <p class="flex justify-between font-bold"><span>Total</span><span>৳{{ number_format($receipt->grand_total, 2) }}</span></p>
                <p class="flex justify-between"><span>Paid</span><span>৳{{ number_format($receipt->paid, 2) }}</span></p>
                <p class="flex justify-between"><span>Due</span><span>৳{{ number_format($receipt->due, 2) }}</span></p>
                @if((float) $receipt->change_due > 0)<p class="flex justify-between"><span>Change</span><span>৳{{ number_format($receipt->change_due, 2) }}</span></p>@endif
                <p class="text-xs text-slate-500">Customer: {{ $receipt->customer?->name ?? 'Walk-in' }}</p>
            </div>
            <p class="mt-3 text-center text-xs text-slate-500">{{ $receiptSettings['footer'] }}</p>
            <button type="button" onclick="window.print()" class="mt-3 w-full rounded-lg bg-[#0F1E3A] px-3 py-2 text-sm text-white print:hidden">Print receipt</button>
        </div>
    @endif

    @if($canManage)
        <div class="mt-6"><livewire:tenant.pos-settings /></div>
    @endif
</div>
