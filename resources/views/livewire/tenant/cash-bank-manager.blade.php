<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <div class="mt-3 grid gap-4 lg:grid-cols-2">
        <form wire:submit="createAccount" class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">New cash / bank account</h2>
            <div class="mt-3 space-y-2">
                <input wire:model="accountName" placeholder="Account name" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <select wire:model="accountType" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="cash">Cash</option><option value="bank">Bank</option></select>
                <select wire:model="provider" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="cash">Cash</option><option value="bank">Bank</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="card">Card</option><option value="other">Other</option></select>
                <input wire:model="accountNumber" placeholder="Account number (optional)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input type="number" step="0.01" min="0" wire:model="openingBalance" placeholder="Opening balance ৳" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <select wire:model="accountBranchId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">All branches</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
            </div>
            <button type="submit" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create account</button>
            <p class="mt-2 text-xs text-slate-500">Balances come from the General Ledger. No bank, bKash or Nagad API integration is claimed — all entries are manual records.</p>
        </form>
        <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">Record a transaction</h2>
            <div class="mt-3 space-y-2">
                <select wire:model="txnType" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="deposit">Deposit (owner capital in)</option><option value="withdrawal">Withdrawal (owner drawings)</option>
                    <option value="receipt">Receipt voucher</option><option value="payment">Payment voucher</option>
                    <option value="advance_in">Customer advance received</option><option value="advance_out">Supplier advance paid</option>
                </select>
                <select wire:model="txnAccountId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Cash/bank account…</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }} ({{ $a->type }})</option>@endforeach</select>
                <input type="number" step="0.01" min="0" wire:model="txnAmount" placeholder="Amount ৳" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input type="date" wire:model="txnDate" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <select wire:model="txnCounterpartId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Counterpart GL account (optional — defaults apply)</option>@foreach($glAccounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }}</option>@endforeach</select>
                @if($txnType === 'advance_in')<select wire:model="txnCustomerId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Customer…</option>@foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>@endif
                @if($txnType === 'advance_out')<select wire:model="txnSupplierId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Supplier…</option>@foreach($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select>@endif
                <input wire:model="txnReference" placeholder="Reference (optional)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input wire:model="txnDescription" placeholder="Description" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            <button type="button" wire:click="recordTransaction" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Record transaction</button>
            <div class="mt-4 border-t border-slate-100 pt-3">
                <h3 class="font-semibold">Transfer between accounts</h3>
                <div class="mt-2 space-y-2">
                    <select wire:model="toAccountId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Destination account…</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
                </div>
                <button type="button" wire:click="transfer" class="mt-2 rounded-lg border border-slate-300 px-4 py-2">Transfer (uses the account and amount above)</button>
            </div>
        </div>
    </div>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Accounts &amp; GL balances</h2>
        <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Name</th><th>Type</th><th>Provider</th><th>Branch</th><th>Balance</th></tr></thead><tbody>
        @foreach($accounts as $a)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $a->name }}</td><td>{{ $a->type }}</td><td>{{ $a->provider }}</td><td>{{ $a->branch?->name ?? 'All' }}</td><td>৳{{ number_format($balances[$a->id] ?? 0, 2) }}</td></tr>@endforeach
        </tbody></table>
        <form wire:submit="reconcile" class="mt-4 flex flex-wrap gap-2">
            <select wire:model="reconcileAccountId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">Reconcile account…</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
            <input type="number" step="0.01" wire:model="statementBalance" placeholder="Statement balance ৳" class="rounded-lg border border-slate-300 px-3 py-2">
            <input type="date" wire:model="statementDate" class="rounded-lg border border-slate-300 px-3 py-2">
            <button type="submit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Reconcile</button>
        </form>
    </div>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Transactions</h2>
        <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Date</th><th>Account</th><th>Type</th><th>Amount</th><th>Reference</th><th>Reconciled</th></tr></thead><tbody>
        @forelse($transactions as $t)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $t->transaction_date->format('d M Y') }}</td><td>{{ $t->cashBankAccount?->name }}</td><td>{{ $t->type }}</td><td>৳{{ number_format((float) $t->amount, 2) }}</td><td>{{ $t->reference }}</td><td>{{ $t->reconciled_at ? 'Yes' : 'No' }}</td></tr>@empty<tr><td colspan="6" class="py-3 text-slate-500">No transactions yet.</td></tr>@endforelse
        </tbody></table>
        <div class="mt-3">{{ $transactions->links() }}</div>
    </div>
</div>
