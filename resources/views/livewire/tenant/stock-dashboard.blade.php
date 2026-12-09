<div>
    <div class="mb-4 grid gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Stock value (weighted average cost)</p>
            <p class="mt-1 text-2xl font-semibold">৳{{ number_format($valuation['total_value'], 2) }}</p>
        </div>
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-5">
            <p class="text-sm text-amber-800">Low-stock lines</p>
            <p class="mt-1 text-2xl font-semibold text-amber-900">{{ $lowStock->count() }}</p>
            <p class="text-xs text-amber-800">At or below reorder level.</p>
        </div>
        <div class="rounded-xl border border-red-200 bg-red-50 p-5">
            <p class="text-sm text-red-800">Expired batches holding stock</p>
            <p class="mt-1 text-2xl font-semibold text-red-900">{{ $expiredStock->count() }}</p>
            <p class="text-xs text-red-800">Expired stock can never be sold or transferred.</p>
        </div>
    </div>

    @if($expiredStock->isNotEmpty())
        <div class="mb-4 rounded-xl border border-red-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold text-red-900">Expired stock on hand</h2>
            <table class="mt-3 w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th class="py-2">Product</th><th>Batch</th><th>Expiry</th><th>Location</th><th class="text-right">Qty</th></tr></thead>
                <tbody>
                @foreach($expiredStock as $b)
                    <tr class="border-t border-slate-100">
                        <td class="py-2 font-medium">{{ $b->product->name }}</td>
                        <td>{{ $b->batch->batch_number }}</td>
                        <td>{{ $b->batch->expiry_date?->toDateString() }}</td>
                        <td>{{ $b->branch->name }} / {{ $b->warehouse->name }}</td>
                        <td class="text-right">{{ $b->quantity }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="mb-4 flex flex-wrap gap-2">
        <input wire:model.live="search" placeholder="Search product or SKU" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select wire:model.live="branchFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All my branches</option>@foreach($branches as $br)<option value="{{ $br->id }}">{{ $br->name }}</option>@endforeach</select>
        <select wire:model.live="warehouseFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All warehouses</option>@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }} ({{ $w->branch->name }})</option>@endforeach</select>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="lowStockOnly"> Low stock only</label>
        <a href="{{ route('app.inventory.operations') }}" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Stock in / out / opening</a>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Stock balances</h2>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Product</th><th>Variant</th><th>Batch</th><th>Location</th><th class="text-right">On hand</th><th class="text-right">Reserved</th><th class="text-right">Available</th><th class="text-right">Avg cost</th><th class="text-right">Value</th></tr></thead>
            <tbody>
            @forelse($balances as $b)
                <tr class="border-t border-slate-100">
                    <td class="py-2 font-medium">{{ $b->product->name }}</td>
                    <td>{{ $b->variant?->name ?? '—' }}</td>
                    <td>
                        @if($b->batch)
                            {{ $b->batch->batch_number }}
                            @if($b->batch->expiry_date)
                                <span class="text-slate-500">(exp {{ $b->batch->expiry_date->toDateString() }})</span>
                            @endif
                        @else
                            —
                        @endif
                    </td>
                    <td>{{ $b->branch->name }} / {{ $b->warehouse->name }}</td>
                    <td class="text-right">{{ $b->quantity }}</td>
                    <td class="text-right">{{ $b->reserved_quantity }}</td>
                    <td class="text-right font-medium">{{ $b->availableQuantity() }}</td>
                    <td class="text-right">৳{{ number_format((float) $b->average_cost, 2) }}</td>
                    <td class="text-right">৳{{ number_format($b->stockValue(), 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="9" class="py-4 text-slate-500">No stock recorded yet. Record opening stock from Stock operations.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $balances->links() }}</div>
    </div>

    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Recent stock movements</h2>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">When</th><th>Type</th><th>Product</th><th>Batch</th><th>Location</th><th class="text-right">Qty</th><th class="text-right">Balance after</th><th>By</th></tr></thead>
            <tbody>
            @forelse($movements as $m)
                <tr class="border-t border-slate-100">
                    <td class="py-2">{{ $m->created_at?->format('Y-m-d H:i') }}</td>
                    <td>{{ $m->movement_type }}</td>
                    <td class="font-medium">{{ $m->product->name }}</td>
                    <td>{{ $m->batch?->batch_number ?? '—' }}</td>
                    <td>{{ $m->branch->name }} / {{ $m->warehouse->name }}</td>
                    <td class="text-right">{{ $m->quantity }}</td>
                    <td class="text-right">{{ $m->balance_after }}</td>
                    <td>{{ $m->performer?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="py-4 text-slate-500">No movements yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
