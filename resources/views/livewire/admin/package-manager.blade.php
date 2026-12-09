<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-6 grid gap-4 lg:grid-cols-3">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
            <h2 class="font-semibold">{{ $editingId ? 'Edit package' : 'New package' }}</h2>
            <form wire:submit.prevent="save" class="mt-4 grid gap-4 sm:grid-cols-2">
                <div><label class="text-sm font-medium">Name</label><input wire:model="name" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Monthly price (BDT)</label><input type="number" step="0.01" wire:model="monthly_price" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Yearly price (BDT)</label><input type="number" step="0.01" wire:model="yearly_price" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Trial days</label><input type="number" wire:model="trial_days" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">User limit</label><input type="number" wire:model="user_limit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Branch limit</label><input type="number" wire:model="branch_limit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Product limit</label><input type="number" wire:model="product_limit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Storage limit (MB)</label><input type="number" wire:model="storage_limit_mb" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Grace period (days)</label><input type="number" wire:model="grace_period_days" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Discount (%)</label><input type="number" step="0.01" wire:model="discount_percent" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div class="sm:col-span-2"><label class="text-sm font-medium">Description</label><textarea wire:model="description" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="is_active"> Active (offered at registration)</label>
                <div class="sm:col-span-2">
                    <p class="text-sm font-medium">Modules</p>
                    <div class="mt-2 flex flex-wrap gap-2">@foreach($modules as $m)<label class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm"><input type="checkbox" wire:model="selectedModules" value="{{ $m->key }}"> {{ $m->name }}</label>@endforeach</div>
                </div>
                <div class="sm:col-span-2">
                    <p class="text-sm font-medium">Features</p>
                    <div class="mt-2 flex flex-wrap gap-2">@foreach($features as $f)<label class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm"><input type="checkbox" wire:model="selectedFeatures" value="{{ $f->key }}"> {{ $f->key }}</label>@endforeach</div>
                </div>
                <div class="flex gap-2 sm:col-span-2">
                    <button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">{{ $editingId ? 'Save changes' : 'Create package' }}</button>
                    <button type="button" wire:click="resetForm" class="rounded-lg border border-slate-300 px-4 py-2.5">Clear form</button>
                </div>
            </form>
        </div>
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">
            <p class="font-semibold">How package changes apply</p>
            <p class="mt-1">Saving a package re-syncs entitlements for every business currently on it. Deactivation is blocked while subscriptions use the package — reassign those businesses first. Archiving hides the package from new registrations only.</p>
        </div>
    </div>

    <div class="grid gap-4 md:grid-cols-2">
        @foreach($plans as $plan)
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-start justify-between">
                <div><h3 class="font-bold">{{ $plan->name }} <span class="text-xs font-normal text-slate-400">{{ $plan->slug }}</span></h3>
                <p class="text-sm text-slate-500">৳{{ number_format($plan->monthly_price) }}/mo · ৳{{ number_format($plan->yearly_price) }}/yr · {{ $plan->trial_days }}-day trial · {{ $plan->subscriptions_count }} active/trial</p></div>
                <span class="rounded-full px-2 py-1 text-xs font-semibold {{ $plan->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">{{ $plan->is_active ? 'Active' : 'Inactive' }}{{ $plan->is_archived ? ' · Archived' : '' }}</span>
            </div>
            <p class="mt-2 text-sm">Limits: {{ $plan->user_limit }} users · {{ $plan->branch_limit }} branches · {{ number_format($plan->product_limit) }} products · {{ number_format($plan->storage_limit_mb) }} MB · grace {{ $plan->grace_period_days }}d · discount {{ $plan->discount_percent }}%</p>
            <p class="mt-1 text-sm"><span class="font-medium">Modules:</span> {{ $plan->modules->pluck('name')->join(', ') ?: 'None' }}</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button wire:click="edit({{ $plan->id }})" class="rounded-lg bg-[#0F1E3A] px-3 py-1.5 text-sm font-semibold text-white">Edit</button>
                <button wire:click="toggleActive({{ $plan->id }})" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">{{ $plan->is_active ? 'Deactivate' : 'Activate' }}</button>
                @if(!$plan->is_archived)<button wire:click="archive({{ $plan->id }})" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Archive</button>
                @else<button wire:click="unarchive({{ $plan->id }})" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Restore</button>@endif
            </div>
        </div>
        @endforeach
    </div>
</div>
