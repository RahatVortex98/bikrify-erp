<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <div class="mt-3 flex flex-wrap gap-2">
        <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search name, phone or code…" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option>
        </select>
        <button type="button" wire:click="$set('showForm', true)" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm text-white">New customer</button>
    </div>

    @if($showForm)
        <form wire:submit="save" class="mt-4 grid gap-3 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm sm:grid-cols-3">
            <label>Code (optional, auto-generated if blank)<input type="text" wire:model="code" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
            <label>Name *<input type="text" wire:model="name" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
            <label>Email<input type="email" wire:model="email" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
            <label>Phone<input type="text" wire:model="phone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
            <label>City<input type="text" wire:model="city" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
            <label>Credit limit (0 = no limit)<input type="number" step="any" min="0" wire:model="credit_limit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
            <label>Opening balance<input type="number" step="any" wire:model="opening_balance" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
            <label>Status
                <select wire:model="status" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="active">Active</option><option value="inactive">Inactive</option></select>
            </label>
            <label class="sm:col-span-2">Address<input type="text" wire:model="address" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
            <label class="sm:col-span-3">Notes<textarea wire:model="notes" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></label>
            <div class="flex gap-2 sm:col-span-3">
                <button type="submit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">{{ $editingId ? 'Update' : 'Create' }} customer</button>
                <button type="button" wire:click="resetForm" class="rounded-lg border border-slate-300 px-4 py-2">Cancel</button>
            </div>
        </form>
    @endif

    <div class="mt-4 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                <tr><th class="px-4 py-2">Code</th><th class="px-4 py-2">Name</th><th class="px-4 py-2">Phone</th><th class="px-4 py-2">City</th><th class="px-4 py-2 text-right">Credit limit</th><th class="px-4 py-2">Status</th><th class="px-4 py-2"></th></tr>
            </thead>
            <tbody>
                @forelse($customers as $customer)
                    <tr class="border-t border-slate-100">
                        <td class="px-4 py-2">{{ $customer->code }}</td>
                        <td class="px-4 py-2 font-medium">{{ $customer->name }}</td>
                        <td class="px-4 py-2">{{ $customer->phone ?? '—' }}</td>
                        <td class="px-4 py-2">{{ $customer->city ?? '—' }}</td>
                        <td class="px-4 py-2 text-right">৳{{ number_format($customer->credit_limit, 2) }}</td>
                        <td class="px-4 py-2">{{ $customer->status }}</td>
                        <td class="px-4 py-2 whitespace-nowrap">
                            <button type="button" wire:click="$set('detailId', {{ $customer->id }})" class="text-[#0F1E3A] underline">Ledger</button>
                            <button type="button" wire:click="edit({{ $customer->id }})" class="ml-2 text-[#0F1E3A] underline">Edit</button>
                            <button type="button" wire:click="delete({{ $customer->id }})" wire:confirm="Delete this customer? Customers with sales history cannot be deleted." class="ml-2 text-red-600 underline">Delete</button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-6 text-center text-slate-500">No customers yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-3">{{ $customers->links() }}</div>

    @if($detail)
        <div class="mt-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex justify-between gap-2">
                <div>
                    <h2 class="text-lg font-bold">{{ $detail->name }} <span class="text-sm font-normal text-slate-500">{{ $detail->code }}</span></h2>
                    <p class="text-sm text-slate-500">{{ $detail->phone ?? '' }} · {{ $detail->city ?? '' }} · Credit limit ৳{{ number_format($detail->credit_limit, 2) }}</p>
                    <p class="mt-1 text-sm"><strong>Outstanding dues: ৳{{ number_format($dues, 2) }}</strong> · Store credit: ৳{{ number_format($storeCredit, 2) }}</p>
                </div>
                <button type="button" wire:click="$set('detailId', null)" class="text-sm text-slate-500 underline">Close</button>
            </div>

            <h3 class="mt-5 font-semibold">Ledger</h3>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                    <tr><th class="px-3 py-2">Date</th><th class="px-3 py-2">Type</th><th class="px-3 py-2">Reference</th><th class="px-3 py-2 text-right">Debit</th><th class="px-3 py-2 text-right">Credit</th><th class="px-3 py-2 text-right">Balance</th></tr>
                </thead>
                <tbody>
                    @foreach($ledger as $entry)
                        <tr class="border-t border-slate-100">
                            <td class="px-3 py-2">{{ $entry['date'] }}</td><td class="px-3 py-2">{{ ucfirst($entry['type']) }}</td>
                            <td class="px-3 py-2">{{ $entry['reference'] }}</td>
                            <td class="px-3 py-2 text-right">{{ $entry['debit'] ? '৳'.number_format($entry['debit'], 2) : '' }}</td>
                            <td class="px-3 py-2 text-right">{{ $entry['credit'] ? '৳'.number_format($entry['credit'], 2) : '' }}</td>
                            <td class="px-3 py-2 text-right font-medium">৳{{ number_format($entry['balance'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="mt-5 grid gap-5 md:grid-cols-2">
                <div>
                    <h3 class="font-semibold">Customer-specific prices (wholesale)</h3>
                    <p class="text-xs text-slate-500">These override tier and list prices for this customer at checkout.</p>
                    <ul class="mt-2 space-y-1 text-sm">
                        @forelse($detail->specialPrices as $row)
                            <li class="flex justify-between"><span>{{ $row->product?->name }} @if($row->variant_id) (variant #{{ $row->variant_id }}) @endif</span>
                                <span>৳{{ number_format($row->price, 2) }} <button type="button" wire:click="removeSpecialPrice({{ $row->id }})" class="ml-1 text-red-600">×</button></span></li>
                        @empty
                            <li class="text-slate-500">No special prices.</li>
                        @endforelse
                    </ul>
                    <div class="mt-3">
                        <input type="text" wire:model.live.debounce.300ms="priceSearch" placeholder="Search product…" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        @if($priceResults !== [])
                            <div class="mt-1 rounded-lg border border-slate-200 bg-white shadow">
                                @foreach($priceResults as $result)
                                    <button type="button" wire:click="selectPriceProduct({{ $result['id'] }})" class="block w-full px-3 py-2 text-left text-sm hover:bg-slate-50">{{ $result['name'] }} · {{ $result['sku'] }}</button>
                                @endforeach
                            </div>
                        @endif
                        @if($priceProductId)
                            <div class="mt-2 flex flex-wrap gap-2">
                                <span class="text-sm font-medium">{{ $priceProductName }}</span>
                                @if($priceVariants !== [])
                                    <select wire:model="priceVariantId" class="rounded-lg border border-slate-300 px-2 py-1.5 text-sm">
                                        <option value="0">All variants</option>
                                        @foreach($priceVariants as $variant)<option value="{{ $variant['id'] }}">{{ $variant['name'] }}</option>@endforeach
                                    </select>
                                @endif
                                <input type="number" step="any" min="0" wire:model="priceValue" placeholder="Price ৳" class="w-32 rounded-lg border border-slate-300 px-2 py-1.5 text-sm">
                                <button type="button" wire:click="saveSpecialPrice" class="rounded-lg bg-[#0F1E3A] px-3 py-1.5 text-sm text-white">Save price</button>
                            </div>
                        @endif
                    </div>
                </div>
                <div>
                    <h3 class="font-semibold">Return history</h3>
                    <ul class="mt-2 space-y-1 text-sm">
                        @forelse($returns as $return)
                            <li>{{ $return->return_no }} · {{ $return->sale?->invoice_no }} · ৳{{ number_format($return->total_value, 2) }} · {{ $return->refund_method }} · {{ $return->created_at->toDateString() }}</li>
                        @empty
                            <li class="text-slate-500">No returns.</li>
                        @endforelse
                    </ul>
                </div>
            </div>
        </div>
    @endif
</div>
