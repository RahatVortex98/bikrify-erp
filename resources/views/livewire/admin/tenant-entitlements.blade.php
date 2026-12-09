<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Business: {{ $tenant->name }}</h2>
        <p class="mt-1 text-sm text-slate-500">Current plan entitlements come from the package. Agreement and manual rows below add to them; they never remove package access. Edit the package itself in Package Management.</p>
        <div class="mt-4">
            <p class="text-sm font-medium">Modules — effective grants</p>
            <div class="mt-2 space-y-2">
            @foreach($modules as $m)
                @php $sources = $moduleSources[$m->key] ?? []; @endphp
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 py-2">
                    <span class="text-sm font-medium">{{ $m->name }} <span class="text-xs text-slate-400">{{ $m->key }}</span></span>
                    <span class="flex items-center gap-2">
                        @if($sources)<span class="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700">{{ implode(', ', array_unique($sources)) }}</span>
                        @else<span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-500">Not entitled</span>
                        <button wire:click="grantModule('{{ $m->key }}')" class="rounded-lg border border-slate-300 px-2 py-1 text-xs">Grant manually</button>@endif
                    </span>
                </div>
            @endforeach
            </div>
        </div>
        <div class="mt-4">
            <p class="text-sm font-medium">Features — effective grants</p>
            <div class="mt-2 flex flex-wrap gap-2">
            @foreach($features as $f)
                @php $sources = $featureSources[$f->key] ?? []; @endphp
                <span class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm">{{ $f->key }}
                @if($sources)<span class="font-semibold text-emerald-700">({{ implode(', ', array_unique($sources)) }})</span>
                @else<button wire:click="grantFeature('{{ $f->key }}')" class="text-xs underline">Grant</button>@endif</span>
            @endforeach
            </div>
        </div>
        @if($manualRows->isNotEmpty())
        <div class="mt-4">
            <p class="text-sm font-medium">Manual grants (revocable)</p>
            <ul class="mt-2 space-y-1 text-sm">@foreach($manualRows as $row)<li class="flex justify-between"><span>{{ $row->module_key ?? $row->feature_key }} — {{ $row->enabled ? 'enabled' : 'revoked' }}</span>@if($row->enabled)<button wire:click="revokeManual({{ $row->id }})" class="text-xs underline">Revoke</button>@endif</li>@endforeach</ul>
        </div>
        @endif
    </div>

    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Custom enterprise agreement</h2>
        <form wire:submit.prevent="saveAgreement" class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Agreement name</label><input wire:model="agreementName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="e.g. Enterprise agreement 2027"></div>
            <div><label class="text-sm font-medium">Negotiated price (BDT)</label><input type="number" step="0.01" wire:model="agreementPrice" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Billing cycle</label><select wire:model="agreementCycle" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></div>
            <div><label class="text-sm font-medium">Support level</label><input wire:model="agreementSupport" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="e.g. Priority"></div>
            <div><label class="text-sm font-medium">Starts</label><input type="date" wire:model="agreementStartsAt" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Ends</label><input type="date" wire:model="agreementEndsAt" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">User limit (overrides plan if set)</label><input type="number" wire:model="agreementUserLimit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Branch limit</label><input type="number" wire:model="agreementBranchLimit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Storage limit (MB)</label><input type="number" wire:model="agreementStorageMb" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Contract reference</label><input wire:model="agreementContractRef" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Internal notes</label><textarea wire:model="agreementNotes" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="agreementActive"> Agreement active</label>
            <div class="sm:col-span-2"><p class="text-sm font-medium">Agreement modules</p>
            <div class="mt-2 flex flex-wrap gap-2">@foreach($modules as $m)<label class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm"><input type="checkbox" wire:model="agreementModules" value="{{ $m->key }}"> {{ $m->name }}</label>@endforeach</div></div>
            <div class="sm:col-span-2"><p class="text-sm font-medium">Agreement features</p>
            <div class="mt-2 flex flex-wrap gap-2">@foreach($features as $f)<label class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm"><input type="checkbox" wire:model="agreementFeatures" value="{{ $f->key }}"> {{ $f->key }}</label>@endforeach</div></div>
            <button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white sm:col-span-2">Save agreement &amp; sync entitlements</button>
        </form>
    </div>
</div>
