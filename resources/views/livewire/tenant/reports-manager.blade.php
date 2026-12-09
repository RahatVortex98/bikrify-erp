<div>
    <div class="flex flex-wrap gap-2">
        <input type="date" wire:model.live="from" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <input type="date" wire:model.live="to" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select wire:model.live="branchFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All branches</option>
            @foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
        </select>
    </div>
    <p class="mt-2 text-xs text-slate-500">Revenue counts completed and returned invoices only. Gross profit is revenue less inventory cost from stock-ledger snapshots. Net profit is not calculated here — it requires expense and accounting integration (a later phase).</p>

    <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-xs text-slate-500">Revenue</p><p class="text-xl font-bold">৳{{ number_format($summary['revenue'], 2) }}</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-xs text-slate-500">Gross profit</p><p class="text-xl font-bold">৳{{ number_format($summary['gross_profit'], 2) }}</p><p class="text-xs text-slate-500">Margin {{ $summary['margin_percent'] }}%</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-xs text-slate-500">Orders</p><p class="text-xl font-bold">{{ $summary['orders'] }}</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-xs text-slate-500">Inventory cost (COGS)</p><p class="text-xl font-bold">৳{{ number_format($summary['cogs'], 2) }}</p></div>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Daily sales</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Date</th><th class="px-2 py-1">Orders</th><th class="px-2 py-1 text-right">Revenue</th><th class="px-2 py-1 text-right">Gross profit</th></tr></thead>
                <tbody>
                    @forelse($daily as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['date'] }}</td><td class="px-2 py-1">{{ $row['orders'] }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['revenue'], 2) }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['gross_profit'], 2) }}</td></tr>
                    @empty<tr><td colspan="4" class="px-2 py-4 text-center text-slate-500">No sales in range.</td></tr>@endforelse
                </tbody>
            </table>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Monthly sales</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Month</th><th class="px-2 py-1">Orders</th><th class="px-2 py-1 text-right">Revenue</th><th class="px-2 py-1 text-right">Gross profit</th></tr></thead>
                <tbody>
                    @forelse($monthly as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['month'] }}</td><td class="px-2 py-1">{{ $row['orders'] }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['revenue'], 2) }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['gross_profit'], 2) }}</td></tr>
                    @empty<tr><td colspan="4" class="px-2 py-4 text-center text-slate-500">No sales in range.</td></tr>@endforelse
                </tbody>
            </table>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Sales by product</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Product</th><th class="px-2 py-1">Qty</th><th class="px-2 py-1 text-right">Revenue</th><th class="px-2 py-1 text-right">Gross profit</th></tr></thead>
                <tbody>
                    @forelse($byProduct as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['name'] }} <span class="text-slate-400">{{ $row['sku'] }}</span></td><td class="px-2 py-1">{{ $row['quantity'] }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['revenue'], 2) }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['gross_profit'], 2) }}</td></tr>
                    @empty<tr><td colspan="4" class="px-2 py-4 text-center text-slate-500">No sales in range.</td></tr>@endforelse
                </tbody>
            </table>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Sales by category</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Category</th><th class="px-2 py-1">Qty</th><th class="px-2 py-1 text-right">Revenue</th><th class="px-2 py-1 text-right">Gross profit</th></tr></thead>
                <tbody>
                    @forelse($byCategory as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['category'] }}</td><td class="px-2 py-1">{{ $row['quantity'] }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['revenue'], 2) }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['gross_profit'], 2) }}</td></tr>
                    @empty<tr><td colspan="4" class="px-2 py-4 text-center text-slate-500">No sales in range.</td></tr>@endforelse
                </tbody>
            </table>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Sales by customer</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Customer</th><th class="px-2 py-1">Orders</th><th class="px-2 py-1 text-right">Revenue</th><th class="px-2 py-1 text-right">Dues</th></tr></thead>
                <tbody>
                    @forelse($byCustomer as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['name'] }}</td><td class="px-2 py-1">{{ $row['orders'] }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['revenue'], 2) }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['outstanding_dues'], 2) }}</td></tr>
                    @empty<tr><td colspan="4" class="px-2 py-4 text-center text-slate-500">No sales in range.</td></tr>@endforelse
                </tbody>
            </table>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Sales by cashier</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Cashier</th><th class="px-2 py-1">Orders</th><th class="px-2 py-1 text-right">Revenue</th></tr></thead>
                <tbody>
                    @forelse($byCashier as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['name'] }}</td><td class="px-2 py-1">{{ $row['orders'] }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['revenue'], 2) }}</td></tr>
                    @empty<tr><td colspan="3" class="px-2 py-4 text-center text-slate-500">No sales in range.</td></tr>@endforelse
                </tbody>
            </table>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Sales by branch</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Branch</th><th class="px-2 py-1">Orders</th><th class="px-2 py-1 text-right">Revenue</th></tr></thead>
                <tbody>
                    @forelse($byBranch as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['name'] }}</td><td class="px-2 py-1">{{ $row['orders'] }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['revenue'], 2) }}</td></tr>
                    @empty<tr><td colspan="3" class="px-2 py-4 text-center text-slate-500">No sales in range.</td></tr>@endforelse
                </tbody>
            </table>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Payment method breakdown</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Method</th><th class="px-2 py-1">Count</th><th class="px-2 py-1 text-right">Received</th><th class="px-2 py-1 text-right">Refunded</th><th class="px-2 py-1 text-right">Net</th></tr></thead>
                <tbody>
                    @forelse($payments as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['method'] }}</td><td class="px-2 py-1">{{ $row['count'] }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['payments'], 2) }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['refunds'], 2) }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['net'], 2) }}</td></tr>
                    @empty<tr><td colspan="5" class="px-2 py-4 text-center text-slate-500">No payments in range.</td></tr>@endforelse
                </tbody>
            </table>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Discounts, tax, returns &amp; refunds</h2>
            <dl class="mt-2 space-y-1 text-sm">
                <p class="flex justify-between"><span>Discounts given</span><span>৳{{ number_format($discountsTax['discounts'], 2) }}</span></p>
                <p class="flex justify-between"><span>Tax collected</span><span>৳{{ number_format($discountsTax['tax'], 2) }}</span></p>
                <p class="flex justify-between"><span>Discounted orders</span><span>{{ $discountsTax['discounted_orders'] }} of {{ $discountsTax['orders'] }}</span></p>
                <p class="flex justify-between"><span>Returns</span><span>{{ $returns['return_count'] }} · ৳{{ number_format($returns['returned_value'], 2) }}</span></p>
                <p class="flex justify-between"><span>Cash refunds</span><span>৳{{ number_format($returns['cash_refunds'], 2) }}</span></p>
                <p class="flex justify-between"><span>Store credit issued</span><span>৳{{ number_format($returns['store_credit_issued'], 2) }}</span></p>
            </dl>
        </section>
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">Outstanding customer dues</h2>
            <table class="mt-2 w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-2 py-1">Customer</th><th class="px-2 py-1 text-right">Dues</th><th class="px-2 py-1 text-right">Store credit</th></tr></thead>
                <tbody>
                    @forelse($dues['customers'] as $row)<tr class="border-t border-slate-100"><td class="px-2 py-1">{{ $row['name'] }} <span class="text-slate-400">{{ $row['code'] }}</span></td><td class="px-2 py-1 text-right">৳{{ number_format($row['outstanding_dues'], 2) }}</td><td class="px-2 py-1 text-right">৳{{ number_format($row['store_credit'], 2) }}</td></tr>
                    @empty<tr><td colspan="3" class="px-2 py-4 text-center text-slate-500">No outstanding dues.</td></tr>@endforelse
                </tbody>
            </table>
            <h3 class="mt-4 font-semibold">Open invoices</h3>
            <ul class="mt-1 space-y-1 text-sm">
                @forelse($dues['open_invoices'] as $invoice)<li class="flex justify-between"><span>{{ $invoice['invoice_no'] }} · {{ $invoice['customer'] }} · {{ $invoice['sold_at'] }}</span><span>৳{{ number_format($invoice['due'], 2) }} due</span></li>
                @empty<li class="text-slate-500">None.</li>@endforelse
            </ul>
        </section>
    </div>
</div>
