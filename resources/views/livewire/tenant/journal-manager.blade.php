<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <form wire:submit="saveDraft" class="mt-3 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">New manual journal entry</h2>
        <p class="mt-1 text-slate-500">Drafts can be edited or deleted. Posting requires total debit = total credit, at least two lines, and an open accounting period. Posted entries are never edited — use reversal.</p>
        <div class="mt-3 flex flex-wrap gap-2">
            <input wire:model="reference" placeholder="Reference (optional, auto-generated)" class="rounded-lg border border-slate-300 px-3 py-2">
            <input type="date" wire:model="entryDate" class="rounded-lg border border-slate-300 px-3 py-2">
            <select wire:model="branchId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">All branches</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
            <input wire:model="description" placeholder="Description" class="w-64 rounded-lg border border-slate-300 px-3 py-2">
        </div>
        @foreach($lines as $i => $line)
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <select wire:model="lines.{{ $i }}.account_id" class="rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Account…</option>
                    @foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }}</option>@endforeach
                </select>
                <input type="number" step="0.01" min="0" wire:model="lines.{{ $i }}.debit" placeholder="Debit ৳" class="w-32 rounded-lg border border-slate-300 px-3 py-2">
                <input type="number" step="0.01" min="0" wire:model="lines.{{ $i }}.credit" placeholder="Credit ৳" class="w-32 rounded-lg border border-slate-300 px-3 py-2">
                <input wire:model="lines.{{ $i }}.description" placeholder="Line note" class="rounded-lg border border-slate-300 px-3 py-2">
                <button type="button" wire:click="removeLine({{ $i }})" class="rounded border border-slate-300 px-2 py-1">Remove</button>
            </div>
        @endforeach
        <div class="mt-3 flex items-center gap-3">
            <button type="button" wire:click="addLine" class="rounded-lg border border-slate-300 px-3 py-2">Add line</button>
            <span>Debit ৳{{ number_format($this->totalDebit, 2) }} · Credit ৳{{ number_format($this->totalCredit, 2) }} · <strong>{{ $this->totalDebit === $this->totalCredit && $this->totalDebit > 0 ? 'Balanced' : 'Not balanced' }}</strong></span>
            <button type="submit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Save draft</button>
        </div>
    </form>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Journal history</h2>
        <div class="mt-3 flex flex-wrap gap-2">
            <input wire:model.live="search" placeholder="Search reference…" class="rounded-lg border border-slate-300 px-3 py-2">
            <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">All statuses</option><option value="draft">Draft</option><option value="posted">Posted</option><option value="reversed">Reversed</option></select>
            <select wire:model.live="typeFilter" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">All types</option>@foreach(['manual','sale','purchase','payment','return','expense','transfer','opening','reversal','register'] as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach</select>
            <input type="date" wire:model.live="from" class="rounded-lg border border-slate-300 px-3 py-2">
            <input type="date" wire:model.live="to" class="rounded-lg border border-slate-300 px-3 py-2">
        </div>
        <table class="mt-3 w-full text-left">
            <thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Date</th><th>Reference</th><th>Type</th><th>Status</th><th>Description</th><th></th></tr></thead>
            <tbody>
            @forelse($entries as $entry)
                <tr class="border-t border-slate-100">
                    <td class="py-1.5">{{ $entry->entry_date->format('d M Y') }}</td>
                    <td class="font-mono">{{ $entry->reference }}</td><td>{{ $entry->type }}</td><td>{{ $entry->status }}</td>
                    <td>{{ $entry->description }}</td>
                    <td class="text-right whitespace-nowrap">
                        <button type="button" wire:click="$set('selectedId', {{ $entry->id }})" class="rounded border border-slate-300 px-2 py-0.5">View</button>
                        @if($entry->status === 'draft')
                            <button type="button" wire:click="postEntry({{ $entry->id }})" class="rounded border border-slate-300 px-2 py-0.5">Post</button>
                            <button type="button" wire:click="deleteEntry({{ $entry->id }})" class="rounded border border-red-200 px-2 py-0.5 text-red-700">Delete</button>
                        @endif
                        @if($entry->status === 'posted')
                            <button type="button" wire:click="reverseEntry({{ $entry->id }})" class="rounded border border-slate-300 px-2 py-0.5">Reverse</button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-3 text-slate-500">No journal entries match.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-3">{{ $entries->links() }}</div>
        @if($selected)
            <div class="mt-4 rounded-lg border border-slate-200 p-4">
                <h3 class="font-semibold">{{ $selected->reference }} — {{ $selected->status }}</h3>
                <table class="mt-2 w-full text-left">
                    <thead><tr class="text-xs text-slate-500 uppercase"><th>Account</th><th>Debit</th><th>Credit</th><th>Note</th></tr></thead>
                    <tbody>
                    @foreach($selected->lines as $line)
                        <tr class="border-t border-slate-100"><td>{{ $line->account?->code }} {{ $line->account?->name }}</td><td>{{ number_format((float) $line->debit, 2) }}</td><td>{{ number_format((float) $line->credit, 2) }}</td><td>{{ $line->description }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
