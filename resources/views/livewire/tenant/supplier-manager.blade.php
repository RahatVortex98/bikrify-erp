<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-4 flex flex-wrap gap-2">
        <input wire:model.live.debounce.300ms="search" placeholder="Search name, code or phone" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option>
        </select>
        <button type="button" wire:click="$set('showForm', true)" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">New supplier</button>
    </div>

    @if($showForm)
    <div class="mb-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">{{ $editingId ? 'Edit supplier' : 'New supplier' }}</h2>
        <form wire:submit.prevent="save" class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Name *</label><input wire:model="name" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Code (blank = auto)</label><input wire:model="code" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Contact person</label><input wire:model="contact_person" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Phone</label><input wire:model="phone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Email</label><input type="email" wire:model="email" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">City</label><input wire:model="city" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Address</label><textarea wire:model="address" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
            <div><label class="text-sm font-medium">Tax ID / BIN</label><input wire:model="tax_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Status</label><select wire:model="status" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
            <div><label class="text-sm font-medium">Credit limit (৳)</label><input type="number" step="0.01" min="0" wire:model="credit_limit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Payment terms (days)</label><input type="number" min="0" wire:model="payment_terms_days" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Opening balance (৳)</label><input type="number" step="0.01" wire:model="opening_balance" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Notes</label><textarea wire:model="notes" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
            <div class="flex gap-2 sm:col-span-2">
                <button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">{{ $editingId ? 'Save changes' : 'Create supplier' }}</button>
                <button type="button" wire:click="resetForm" class="rounded-lg border border-slate-300 px-4 py-2.5">Cancel</button>
            </div>
        </form>
    </div>
    @endif

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Code</th><th>Name</th><th>Phone</th><th>Credit limit</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse($suppliers as $s)
                <tr class="border-t border-slate-100">
                    <td class="py-2 font-medium">{{ $s->code ?? '—' }}</td>
                    <td>{{ $s->name }}</td>
                    <td>{{ $s->phone ?? '—' }}</td>
                    <td>৳{{ number_format((float) $s->credit_limit, 2) }}</td>
                    <td>{{ $s->status }}</td>
                    <td class="text-right">
                        <button wire:click="showLedger({{ $s->id }})" class="text-sm underline">Ledger</button>
                        <button wire:click="edit({{ $s->id }})" class="ml-2 text-sm underline">Edit</button>
                        <button wire:click="delete({{ $s->id }})" wire:confirm="Delete this supplier?" class="ml-2 text-sm text-red-600 underline">Delete</button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 text-slate-500">No suppliers yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $suppliers->links() }}</div>
    </div>

    @if($ledger && $ledgerSupplier)
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Ledger — {{ $ledgerSupplier->name }} ({{ $ledgerSupplier->code }})</h2>
        <p class="mt-1 text-sm text-slate-500">Balance due: <strong>৳{{ number_format($ledger['balance'], 2) }}</strong> · Opening balance ৳{{ number_format((float) $ledgerSupplier->opening_balance, 2) }}</p>
        <table class="mt-3 w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Date</th><th>Type</th><th>Reference</th><th>Description</th><th class="text-right">Debit</th><th class="text-right">Credit</th><th class="text-right">Balance</th></tr></thead>
            <tbody>
            @foreach($ledger['entries'] as $e)
                <tr class="border-t border-slate-100">
                    <td class="py-2">{{ $e['date'] ?? '—' }}</td><td>{{ $e['type'] }}</td><td>{{ $e['reference'] }}</td><td>{{ $e['description'] }}</td>
                    <td class="text-right">{{ $e['debit'] ? number_format($e['debit'], 2) : '—' }}</td>
                    <td class="text-right">{{ $e['credit'] ? number_format($e['credit'], 2) : '—' }}</td>
                    <td class="text-right font-medium">{{ number_format($e['balance'], 2) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</div>
