<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <div class="mt-3 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Aging — GL balance {{ $aging['gl_balance'] }} · operational total {{ $aging['totals']['total'] }} · difference {{ $aging['difference'] }}</h2>
        <p class="mt-1 text-slate-500">A difference of 0 means the customer ledger reconciles with the General Ledger. Advances held: {{ $aging['totals']['advances'] }}.</p>
        <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Customer</th><th>Current</th><th>1–30</th><th>31–60</th><th>61–90</th><th>90+</th><th>Total due</th><th>Advances</th><th></th></tr></thead><tbody>
        @foreach($aging['rows'] as $row)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $row['customer']->name ?? 'Walk-in' }}</td><td>{{ $row['buckets']['current'] }}</td><td>{{ $row['buckets']['d30'] }}</td><td>{{ $row['buckets']['d60'] }}</td><td>{{ $row['buckets']['d90'] }}</td><td>{{ $row['buckets']['over90'] }}</td><td>{{ $row['total'] }}</td><td>{{ $row['advances'] }}</td><td>@if($row['customer'])<button type="button" wire:click="selectCustomer({{ $row['customer']->id }})" class="rounded border border-slate-300 px-2 py-0.5">Statement</button>@endif</td></tr>@endforeach
        </tbody></table>
    </div>
    <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">Record customer advance</h2>
            <div class="mt-3 space-y-2">
                <select wire:model="advanceCustomerId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Customer…</option>@foreach($list as $item)<option value="{{ $item['customer']->id }}">{{ $item['customer']->name }}</option>@endforeach</select>
                <select wire:model="advanceAccountId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Cash/bank account…</option>@foreach($cashBankAccounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
                <input type="number" step="0.01" min="0" wire:model="advanceAmount" placeholder="Amount ৳" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input type="date" wire:model="advanceDate" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input wire:model="advanceReference" placeholder="Reference (optional)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            <button type="button" wire:click="recordAdvance" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Record advance</button>
            <p class="mt-2 text-xs text-slate-500">Apply an advance to an invoice from Sales with payment method “advance”.</p>
        </div>
        @if($statement)
        <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">Statement — {{ $statement['customer']->name }}</h2>
            <p class="mt-1 text-slate-500">Dues ৳{{ number_format($statement['dues'], 2) }} · Store credit ৳{{ number_format($statement['store_credit'], 2) }} · Advances held ৳{{ number_format($statement['advances'], 2) }} · GL balance for this customer ৳{{ $statement['gl_customer_balance'] }}</p>
            <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Date</th><th>Type</th><th>Reference</th><th>Debit</th><th>Credit</th><th>Balance</th></tr></thead><tbody>
            @foreach($statement['ledger'] as $e)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $e['date'] }}</td><td>{{ $e['type'] }}</td><td>{{ $e['reference'] }}</td><td>{{ $e['debit'] }}</td><td>{{ $e['credit'] }}</td><td>{{ $e['balance'] }}</td></tr>@endforeach
            </tbody></table>
        </div>
        @endif
    </div>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Customers</h2>
        <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Customer</th><th>Code</th><th>Dues</th><th>Store credit</th><th></th></tr></thead><tbody>
        @foreach($list as $item)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $item['customer']->name }}</td><td>{{ $item['customer']->code }}</td><td>৳{{ number_format($item['dues'], 2) }}</td><td>৳{{ number_format($item['store_credit'], 2) }}</td><td class="text-right"><button type="button" wire:click="selectCustomer({{ $item['customer']->id }})" class="rounded border border-slate-300 px-2 py-0.5">Statement</button></td></tr>@endforeach
        </tbody></table>
    </div>
</div>
