<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <div class="mt-3 flex flex-wrap gap-2">
        <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search invoice number…" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All statuses</option>
            @foreach(\App\Models\Sale::STATUSES as $status)<option value="{{ $status }}">{{ ucfirst($status) }}</option>@endforeach
        </select>
        <select wire:model.live="branchFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All branches</option>
            @foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
        </select>
        <input type="date" wire:model.live="from" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <input type="date" wire:model.live="to" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
    </div>

    <div class="mt-4 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                <tr><th class="px-4 py-2">Invoice</th><th class="px-4 py-2">Date</th><th class="px-4 py-2">Customer</th><th class="px-4 py-2">Branch</th><th class="px-4 py-2">Cashier</th><th class="px-4 py-2 text-right">Total</th><th class="px-4 py-2 text-right">Paid</th><th class="px-4 py-2 text-right">Due</th><th class="px-4 py-2">Status</th><th class="px-4 py-2"></th></tr>
            </thead>
            <tbody>
                @forelse($salesList as $sale)
                    <tr class="border-t border-slate-100">
                        <td class="px-4 py-2 font-medium">{{ $sale->invoice_no }}</td>
                        <td class="px-4 py-2">{{ $sale->sold_at?->format('d M Y H:i') ?? '—' }}</td>
                        <td class="px-4 py-2">{{ $sale->customer?->name ?? 'Walk-in' }}</td>
                        <td class="px-4 py-2">{{ $sale->branch?->name }}</td>
                        <td class="px-4 py-2">{{ $sale->cashier?->name ?? '—' }}</td>
                        <td class="px-4 py-2 text-right">৳{{ number_format($sale->grand_total, 2) }}</td>
                        <td class="px-4 py-2 text-right">৳{{ number_format($sale->paid, 2) }}</td>
                        <td class="px-4 py-2 text-right">৳{{ number_format($sale->dueAmount(), 2) }}</td>
                        <td class="px-4 py-2"><span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs">{{ $sale->status }}</span></td>
                        <td class="px-4 py-2"><button type="button" wire:click="selectSale({{ $sale->id }})" class="text-[#0F1E3A] underline">View</button></td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="px-4 py-6 text-center text-slate-500">No sales found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-3">{{ $salesList->links() }}</div>

    @if($selected)
        <div class="mt-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 class="text-lg font-bold">Invoice {{ $selected->invoice_no }}</h2>
                    <p class="text-sm text-slate-500">{{ $selected->sold_at?->format('d M Y, h:i A') }} · {{ $selected->branch?->name }} · Cashier: {{ $selected->cashier?->name ?? '—' }} · Customer: {{ $selected->customer?->name ?? 'Walk-in' }}</p>
                    @if($selected->status === 'cancelled')<p class="mt-1 text-sm text-red-700">Cancelled {{ $selected->cancelled_at?->format('d M Y H:i') }} — {{ $selected->cancel_reason ?? 'no reason recorded' }}. Stock was reversed through new ledger movements; the original invoice is preserved.</p>@endif
                </div>
                <button type="button" wire:click="clearSelection" class="text-sm text-slate-500 underline">Close</button>
            </div>

            <table class="mt-4 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                    <tr><th class="px-3 py-2">Product</th><th class="px-3 py-2">Qty</th><th class="px-3 py-2 text-right">Price</th><th class="px-3 py-2 text-right">Discount</th><th class="px-3 py-2 text-right">Tax</th><th class="px-3 py-2 text-right">Total</th><th class="px-3 py-2 text-right">Returned</th></tr>
                </thead>
                <tbody>
                    @foreach($selected->items as $item)
                        <tr class="border-t border-slate-100">
                            <td class="px-3 py-2">{{ $item->product?->name }} @if($item->variant_id) <span class="text-slate-400">({{ $item->variant?->name }})</span>@endif</td>
                            <td class="px-3 py-2">{{ $item->quantity }} {{ $item->unit_name }}</td>
                            <td class="px-3 py-2 text-right">৳{{ number_format($item->unit_price, 2) }}</td>
                            <td class="px-3 py-2 text-right">৳{{ number_format($item->discount_amount, 2) }}</td>
                            <td class="px-3 py-2 text-right">{{ $item->tax_percent }}%</td>
                            <td class="px-3 py-2 text-right">৳{{ number_format($item->line_total, 2) }}</td>
                            <td class="px-3 py-2 text-right">{{ $item->returned_quantity }} / {{ $item->base_quantity }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="mt-3 space-y-1 text-right text-sm">
                <p>Subtotal ৳{{ number_format($selected->subtotal, 2) }} · Discount ৳{{ number_format($selected->discount_total, 2) }} · Tax ৳{{ number_format($selected->tax_total, 2) }}</p>
                <p class="font-bold">Grand total ৳{{ number_format($selected->grand_total, 2) }} · Paid ৳{{ number_format($selected->paid, 2) }} · Due ৳{{ number_format($selected->dueAmount(), 2) }}</p>
                @if((float) $selected->change_due > 0)<p>Change given ৳{{ number_format($selected->change_due, 2) }}</p>@endif
            </div>

            <div class="mt-4 grid gap-4 md:grid-cols-2">
                <div>
                    <h3 class="font-semibold">Payments &amp; refunds</h3>
                    <ul class="mt-2 space-y-1 text-sm">
                        @forelse($selected->payments as $payment)
                            <li class="flex justify-between"><span>{{ $payment->paid_at->toDateString() }} · {{ $payment->kind }} · {{ $payment->payment_method }} @if($payment->reference) ({{ $payment->reference }}) @endif</span><span>৳{{ number_format($payment->amount, 2) }}</span></li>
                        @empty
                            <li class="text-slate-500">No payments recorded — this sale is on credit.</li>
                        @endforelse
                    </ul>
                    @if($selected->isCompleted() && $selected->dueAmount() > 0)
                        <form wire:submit="recordPayment" class="mt-3 flex flex-wrap gap-2">
                            <input type="number" step="any" min="0" wire:model="payAmount" placeholder="Amount ৳" required class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <select wire:model="payMethod" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                <option value="cash">Cash</option><option value="card">Card</option><option value="bank">Bank transfer</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="store_credit">Store credit</option><option value="other">Other</option>
                            </select>
                            <input type="text" wire:model="payReference" placeholder="Reference (optional)" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <button type="submit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm text-white">Record payment</button>
                        </form>
                        <p class="mt-1 text-xs text-slate-500">Manual record only — no gateway. Overpayment is rejected; cash over-tender becomes change.</p>
                    @endif
                </div>
                <div>
                    <h3 class="font-semibold">Returns</h3>
                    <ul class="mt-2 space-y-1 text-sm">
                        @forelse($selected->returns as $return)
                            <li>{{ $return->return_no }} · ৳{{ number_format($return->total_value, 2) }} · {{ $return->refund_method }} @if($return->reason) — {{ $return->reason }} @endif</li>
                        @empty
                            <li class="text-slate-500">No returns.</li>
                        @endforelse
                    </ul>
                    @if($selected->isCompleted())
                        <div class="mt-3 flex gap-2">
                            <button type="button" wire:click="$set('showReturn', true)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">New return / exchange</button>
                            <button type="button" wire:click="$set('showCancel', true)" class="rounded-lg border border-red-200 px-4 py-2 text-sm text-red-700">Cancel sale</button>
                        </div>
                    @endif
                    @if($showCancel)
                        <div class="mt-3 rounded-lg border border-red-200 p-3 text-sm">
                            <p>Cancelling posts reversal stock movements and preserves this invoice. Sales with returns cannot be cancelled.</p>
                            <input type="text" wire:model="cancelReason" placeholder="Cancellation reason" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2">
                            <div class="mt-2 flex gap-2">
                                <button type="button" wire:click="cancelSale" class="rounded-lg bg-red-600 px-4 py-2 text-white">Confirm cancellation</button>
                                <button type="button" wire:click="$set('showCancel', false)" class="rounded-lg border border-slate-300 px-4 py-2">Back</button>
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            @if($showReturn)
                <div class="mt-5 rounded-lg border border-slate-200 p-4">
                    <h3 class="font-semibold">Return / exchange</h3>
                    <p class="mt-1 text-xs text-slate-500">Returns create new ledger movements — history is never edited. Unrestocked (damaged) goods stay out of stock. Serials must match the ones sold on this invoice.</p>
                    <div class="mt-3 space-y-3">
                        @foreach($returnLines as $key => $row)
                            <div class="grid gap-2 text-sm md:grid-cols-6">
                                <span class="font-medium">{{ $row['name'] }}</span>
                                <label>Qty ({{ $row['unit'] }}, max {{ $row['max_qty'] }})
                                    <input type="number" step="any" min="0" wire:model="returnLines.{{ $key }}.return_qty" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5">
                                </label>
                                <label class="flex items-center gap-1"><input type="checkbox" wire:model="returnLines.{{ $key }}.restock"> Restock</label>
                                <label>Batch
                                    <select wire:model="returnLines.{{ $key }}.batch_id" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5">
                                        <option value="0">Original sale batches</option>
                                        @foreach($row['batches'] as $batch)<option value="{{ $batch['id'] }}">{{ $batch['number'] }}</option>@endforeach
                                    </select>
                                </label>
                                <label>Serials
                                    <input type="text" wire:model="returnLines.{{ $key }}.serials" placeholder="Comma separated" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5">
                                </label>
                                <label>Inspection notes
                                    <input type="text" wire:model="returnLines.{{ $key }}.inspection_notes" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5">
                                </label>
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-4 flex flex-wrap gap-2 text-sm">
                        <input type="text" wire:model="returnReason" placeholder="Return reason" class="rounded-lg border border-slate-300 px-3 py-2">
                        <select wire:model="refundMethod" class="rounded-lg border border-slate-300 px-3 py-2">
                            <option value="none">No refund (reduces dues only)</option>
                            <option value="cash">Refund: cash</option><option value="card">Refund: card</option>
                            <option value="bank">Refund: bank</option><option value="bkash">Refund: bKash</option>
                            <option value="nagad">Refund: Nagad</option><option value="other">Refund: other</option>
                            <option value="store_credit">Store credit</option>
                        </select>
                        <label class="flex items-center gap-1"><input type="checkbox" wire:model="isExchange"> Exchange (replacement sale)</label>
                    </div>
                    @if($isExchange)
                        <div class="mt-3">
                            <input type="text" wire:model.live.debounce.300ms="exchangeSearch" placeholder="Search replacement product…" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @if($exchangeResults !== [])
                                <div class="mt-1 rounded-lg border border-slate-200 bg-white shadow">
                                    @foreach($exchangeResults as $result)
                                        <button type="button" wire:click="addExchangeLine({{ $result['id'] }})" class="block w-full px-3 py-2 text-left text-sm hover:bg-slate-50">{{ $result['name'] }} · {{ $result['sku'] }} · ৳{{ number_format($result['price'], 2) }}</button>
                                    @endforeach
                                </div>
                            @endif
                            @foreach($exchangeLines as $i => $line)
                                <div class="mt-2 flex gap-2 text-sm">
                                    <span class="flex-1">{{ $line['name'] }}</span>
                                    @if($line['variants'] !== [])
                                        <select wire:model="exchangeLines.{{ $i }}.variant_id" class="rounded-lg border border-slate-300 px-2 py-1.5">
                                            <option value="0">Standard</option>
                                            @foreach($line['variants'] as $variant)<option value="{{ $variant['id'] }}">{{ $variant['name'] }}</option>@endforeach
                                        </select>
                                    @endif
                                    <input type="number" step="any" min="0" wire:model="exchangeLines.{{ $i }}.quantity" class="w-24 rounded-lg border border-slate-300 px-2 py-1.5">
                                    <button type="button" wire:click="removeExchangeLine({{ $i }})" class="text-red-600">×</button>
                                </div>
                            @endforeach
                            <p class="mt-1 text-xs text-slate-500">The return's value settles against the replacement sale as exchange credit; any price difference is payable normally.</p>
                        </div>
                    @endif
                    <div class="mt-4 flex gap-2">
                        <button type="button" wire:click="submitReturn" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm text-white">Submit return{{ $isExchange ? ' & exchange' : '' }}</button>
                        <button type="button" wire:click="$set('showReturn', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Cancel</button>
                    </div>
                </div>
            @endif

            <button type="button" onclick="window.print()" class="mt-4 rounded-lg border border-slate-300 px-4 py-2 text-sm print:hidden">Print invoice</button>
        </div>
    @endif
</div>
