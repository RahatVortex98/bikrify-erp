<div>
    @if($errors->any())
        <div class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <form wire:submit="loadLedger" class="mt-3 flex flex-wrap gap-2 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <select wire:model="accountId" class="rounded-lg border border-slate-300 px-3 py-2">
            <option value="">Choose an account…</option>
            @foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }} ({{ $a->type }})</option>@endforeach
        </select>
        <input type="date" wire:model="from" class="rounded-lg border border-slate-300 px-3 py-2">
        <input type="date" wire:model="to" class="rounded-lg border border-slate-300 px-3 py-2">
        <select wire:model="branchFilter" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">All branches</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
        <button type="submit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Show ledger</button>
    </form>
    @if($ledger)
        <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">{{ $ledger['account']->code }} — {{ $ledger['account']->name }}</h2>
            <p class="mt-1 text-slate-500">Opening balance ৳{{ number_format((float) $ledger['opening'], 2) }} (normal-balance direction) · Closing balance ৳{{ number_format((float) $ledger['closing'], 2) }}. Posted entries only.</p>
            <table class="mt-3 w-full text-left">
                <thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Date</th><th>Reference</th><th>Description</th><th>Debit</th><th>Credit</th><th>Running balance</th></tr></thead>
                <tbody>
                @forelse($ledger['entries'] as $e)
                    <tr class="border-t border-slate-100"><td class="py-1.5">{{ $e['date'] }}</td><td class="font-mono">{{ $e['reference'] }}</td><td>{{ $e['description'] }}</td><td>{{ $e['debit'] }}</td><td>{{ $e['credit'] }}</td><td>{{ $e['balance'] }}</td></tr>
                @empty
                    <tr><td colspan="6" class="py-3 text-slate-500">No posted entries in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endif
</div>
