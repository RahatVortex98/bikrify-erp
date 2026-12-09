<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <div class="mt-3 grid gap-4 lg:grid-cols-2">
        <form wire:submit="createFiscalYear" class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">New fiscal year</h2>
            <p class="mt-1 text-slate-500">Bangladesh fiscal years run 1 July – 30 June. Monthly periods are created automatically.</p>
            <div class="mt-3 space-y-2">
                <input wire:model="fyName" placeholder="Name, e.g. FY 2026-27" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input type="date" wire:model="fyStart" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input type="date" wire:model="fyEnd" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            <button type="submit" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create fiscal year</button>
        </form>
        <form wire:submit="createTaxRate" class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">Tax / VAT rates</h2>
            <p class="mt-1 text-slate-500">Configurable rates and effective dates. Journals post the tax total computed by sales/purchases to the VAT payable account. No NBR, Mushak or VAT compliance is claimed.</p>
            <div class="mt-3 space-y-2">
                <input wire:model="taxName" placeholder="Rate name, e.g. VAT 15%" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input type="number" step="0.01" min="0" max="100" wire:model="taxRate" placeholder="Rate %" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <select wire:model="taxAccountId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Tax account…</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }}</option>@endforeach</select>
                <input type="date" wire:model="taxFrom" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            <button type="submit" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Save tax rate</button>
            <ul class="mt-3 space-y-1">
                @foreach($taxRates as $r)<li>{{ $r->name }} — {{ $r->rate }}% from {{ $r->effective_from->format('d M Y') }} ({{ $r->is_active ? 'active' : 'inactive' }}) <button type="button" wire:click="toggleTaxRate({{ $r->id }})" class="rounded border border-slate-300 px-2 py-0.5">Toggle</button></li>@endforeach
            </ul>
        </form>
    </div>
    <form wire:submit="saveMapping" class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Account mappings</h2>
        <div class="mt-3 flex flex-wrap gap-2">
            <select wire:model="mappingKey" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">Mapping…</option>@foreach($mappingKeys as $key)<option value="{{ $key }}">{{ $key }}</option>@endforeach</select>
            <select wire:model="mappingAccountId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">Account…</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }}</option>@endforeach</select>
            <button type="submit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Save mapping</button>
        </div>
        <ul class="mt-3 space-y-0.5 text-xs text-slate-500">@foreach($mappings as $m)<li>{{ $m->key }} → {{ $m->account?->code }} {{ $m->account?->name }} @if($m->branch_id > 0)(branch {{ $m->branch_id }})@endif</li>@endforeach</ul>
    </form>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Fiscal years &amp; periods</h2>
        <p class="mt-1 text-slate-500">Locked periods reject new postings. Lock a period only after its reports are final.</p>
        @foreach($fiscalYears as $fy)
            <div class="mt-3">
                <p><strong>{{ $fy->name }}</strong> · {{ $fy->start_date->format('d M Y') }} – {{ $fy->end_date->format('d M Y') }} · {{ $fy->status }}</p>
                <div class="mt-1 flex flex-wrap gap-2">
                    @if($fy->status === 'open')<button type="button" wire:click="closeFiscalYear({{ $fy->id }})" class="rounded border border-slate-300 px-2 py-0.5">Close year (transfer profit/loss to Retained Earnings)</button>@else<button type="button" wire:click="reopenFiscalYear({{ $fy->id }})" class="rounded border border-slate-300 px-2 py-0.5">Reopen year (reverse closing entry)</button>@endif
                    <button type="button" wire:click="initializeAccounting" class="rounded border border-slate-300 px-2 py-0.5">Initialize / repair accounting defaults</button>
                </div>
                <div class="mt-1 flex flex-wrap gap-1">
                    @foreach($fy->periods as $p)
                        <span class="rounded border border-slate-200 px-2 py-0.5 text-xs">{{ $p->name }} ({{ $p->status }})
                            @if($p->status === 'open')<button type="button" wire:click="lockPeriod({{ $p->id }})" class="text-red-700">Lock</button>@else<button type="button" wire:click="unlockPeriod({{ $p->id }})" class="text-emerald-700">Unlock</button>@endif
                        </span>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>
</div>
