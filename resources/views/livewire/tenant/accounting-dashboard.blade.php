<div>
    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Cash &amp; bank</p><p class="mt-1 text-2xl font-bold">৳{{ number_format($stats['cash'] ?? 0, 2) }}</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Accounts receivable</p><p class="mt-1 text-2xl font-bold">৳{{ number_format((float) ($stats['receivable'] ?? 0), 2) }}</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Accounts payable</p><p class="mt-1 text-2xl font-bold">৳{{ number_format((float) ($stats['payable'] ?? 0), 2) }}</p></div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Net profit (this month)</p><p class="mt-1 text-2xl font-bold">৳{{ number_format((float) ($stats['net_profit_month'] ?? 0), 2) }}</p><p class="mt-1 text-xs text-slate-500">From posted journals only. Gross profit is not net profit.</p></div>
    </div>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <p>Trial balance: <strong>{{ ($stats['trial_balanced'] ?? false) ? 'Balanced' : 'OUT OF BALANCE' }}</strong> — debits ৳{{ number_format((float) ($stats['trial_debit'] ?? 0), 2) }}, credits ৳{{ number_format((float) ($stats['trial_credit'] ?? 0), 2) }}.</p>
        <p class="mt-1 text-slate-500">All figures are real database values from posted journal entries. Draft journals never affect balances.</p>
    </div>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Recent journal entries</h2>
        <ul class="mt-2 space-y-1 text-sm">
            @forelse($recentJournals as $entry)
                <li>{{ $entry->entry_date->format('d M Y') }} · <strong>{{ $entry->reference }}</strong> · {{ $entry->type }} · {{ $entry->status }} · {{ $entry->description }}</li>
            @empty
                <li class="text-slate-500">No journal entries yet. Complete a sale or purchase, or create a manual journal.</li>
            @endforelse
        </ul>
    </div>
</div>
