<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <div class="mt-3 grid gap-4 lg:grid-cols-2">
        <form wire:submit="openRegister" class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">Open a register</h2>
            <p class="mt-1 text-slate-500">One open session per cashier per branch. Cash sales post to the open session automatically.</p>
            <div class="mt-3 flex gap-2">
                <select wire:model="branch_id" class="rounded-lg border border-slate-300 px-3 py-2">
                    @foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                </select>
                <input type="number" step="any" min="0" wire:model="openingCash" placeholder="Opening cash ৳" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            <input type="text" wire:model="openNotes" placeholder="Notes (optional)" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2">
            <button type="submit" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Open register</button>
        </form>

        <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">Open sessions</h2>
            @forelse($openSessions as $session)
                <div class="mt-3 rounded-lg border border-slate-100 p-3">
                    <p><strong>{{ $session->branch?->name }}</strong> · {{ $session->cashier?->name }} · opened {{ $session->opened_at?->format('d M Y H:i') }}</p>
                    <p>Opening ৳{{ number_format($session->opening_cash, 2) }} · Expected now ৳{{ number_format($expected[$session->id] ?? 0, 2) }}</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <select wire:model="movementType" class="rounded-lg border border-slate-300 px-2 py-1.5">
                            <option value="deposit">Deposit</option><option value="withdrawal">Withdrawal</option><option value="expense">Cash expense</option>
                        </select>
                        <input type="number" step="any" min="0" wire:model="movementAmount" placeholder="Amount ৳" class="w-32 rounded-lg border border-slate-300 px-2 py-1.5">
                        <input type="text" wire:model="movementNotes" placeholder="Note" class="w-40 rounded-lg border border-slate-300 px-2 py-1.5">
                        <button type="button" wire:click="recordMovementFor({{ $session->id }})" class="rounded-lg border border-slate-300 px-3 py-1.5">Record</button>
                    </div>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <input type="number" step="any" min="0" wire:model="countedCash" placeholder="Counted cash ৳" class="w-40 rounded-lg border border-slate-300 px-2 py-1.5">
                        <input type="text" wire:model="closeNotes" placeholder="Closing note" class="w-40 rounded-lg border border-slate-300 px-2 py-1.5">
                        <button type="button" wire:click="closeRegisterFor({{ $session->id }})" class="rounded-lg bg-[#0F1E3A] px-3 py-1.5 text-white">Close register</button>
                    </div>
                    <ul class="mt-2 space-y-0.5 text-xs text-slate-500">
                        @foreach($session->movements as $movement)
                            <li>{{ $movement->created_at->format('H:i') }} · {{ $movement->type }} · ৳{{ number_format($movement->amount, 2) }} @if($movement->notes) — {{ $movement->notes }} @endif</li>
                        @endforeach
                    </ul>
                </div>
            @empty
                <p class="mt-2 text-slate-500">No open sessions.</p>
            @endforelse
        </div>
    </div>

    <div class="mt-4 flex gap-2">
        <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All sessions</option><option value="open">Open</option><option value="closed">Closed</option>
        </select>
        <select wire:model.live="branchFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All branches</option>
            @foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
        </select>
    </div>

    <div class="mt-3 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                <tr><th class="px-4 py-2">Branch</th><th class="px-4 py-2">Cashier</th><th class="px-4 py-2">Opened</th><th class="px-4 py-2">Closed</th><th class="px-4 py-2 text-right">Opening</th><th class="px-4 py-2 text-right">Expected</th><th class="px-4 py-2 text-right">Counted</th><th class="px-4 py-2 text-right">Difference</th><th class="px-4 py-2">Status</th></tr>
            </thead>
            <tbody>
                @forelse($sessions as $session)
                    <tr class="border-t border-slate-100">
                        <td class="px-4 py-2">{{ $session->branch?->name }}</td>
                        <td class="px-4 py-2">{{ $session->cashier?->name }}</td>
                        <td class="px-4 py-2">{{ $session->opened_at?->format('d M Y H:i') }}</td>
                        <td class="px-4 py-2">{{ $session->closed_at?->format('d M Y H:i') ?? '—' }}</td>
                        <td class="px-4 py-2 text-right">৳{{ number_format($session->opening_cash, 2) }}</td>
                        <td class="px-4 py-2 text-right">{{ $session->expected_cash !== null ? '৳'.number_format($session->expected_cash, 2) : '—' }}</td>
                        <td class="px-4 py-2 text-right">{{ $session->counted_cash !== null ? '৳'.number_format($session->counted_cash, 2) : '—' }}</td>
                        <td class="px-4 py-2 text-right">{{ $session->difference !== null ? '৳'.number_format($session->difference, 2) : '—' }}</td>
                        <td class="px-4 py-2">{{ $session->status }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="px-4 py-6 text-center text-slate-500">No register sessions yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-3">{{ $sessions->links() }}</div>
</div>
