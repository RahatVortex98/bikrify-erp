<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
    <div class="grid gap-4 lg:grid-cols-2">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">{{ $editingId ? 'Edit industry profile' : 'New industry profile' }}</h2>
            <form wire:submit.prevent="save" class="mt-4 space-y-4">
                <div><label class="text-sm font-medium">Name</label><input wire:model="name" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Description</label><textarea wire:model="description" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
                <div><label class="text-sm font-medium">Sort order</label><input type="number" wire:model="sort_order" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="is_active"> Active</label>
                <div><p class="text-sm font-medium">Modules offered to this industry</p>
                <div class="mt-2 flex flex-wrap gap-2">@foreach($modules as $m)<label class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm"><input type="checkbox" wire:model="selectedModules" value="{{ $m->key }}"> {{ $m->name }}</label>@endforeach</div></div>
                <div><p class="text-sm font-medium">Inventory behaviour</p>
                <div class="mt-2 flex flex-wrap gap-2">@foreach($behaviours as $b)<label class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm"><input type="checkbox" wire:model="selectedBehaviours" value="{{ $b }}"> {{ $b }}</label>@endforeach</div></div>
                <div class="flex gap-2"><button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">{{ $editingId ? 'Save changes' : 'Create profile' }}</button><button type="button" wire:click="resetForm" class="rounded-lg border border-slate-300 px-4 py-2.5">Clear</button></div>
            </form>
        </div>
        <div class="space-y-4">
            @foreach($profiles as $p)
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex justify-between"><h3 class="font-bold">{{ $p->name }}</h3><span class="text-xs text-slate-400">{{ $p->tenants_count }} business(es) · {{ $p->is_active ? 'Active' : 'Inactive' }}</span></div>
                <p class="mt-1 text-sm text-slate-500">{{ $p->description }}</p>
                <p class="mt-1 text-sm">Modules: {{ implode(', ', (array) ($p->modules ?? [])) ?: 'None' }}</p>
                <p class="text-sm">Behaviour: {{ implode(', ', (array) ($p->inventory_behaviour ?? [])) ?: 'standard' }}</p>
                <button wire:click="edit({{ $p->id }})" class="mt-3 rounded-lg bg-[#0F1E3A] px-3 py-1.5 text-sm font-semibold text-white">Edit</button>
            </div>
            @endforeach
        </div>
    </div>
</div>
