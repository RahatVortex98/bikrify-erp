<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-4 flex gap-2">
        @foreach(['categories' => 'Categories', 'brands' => 'Brands', 'units' => 'Units'] as $key => $label)
            <button type="button" wire:click="setTab('{{ $key }}')" class="rounded-lg px-4 py-2 text-sm font-medium {{ $tab === $key ? 'bg-[#0F1E3A] text-white' : 'border border-slate-300 bg-white' }}">{{ $label }}</button>
        @endforeach
    </div>

    @if($tab === 'categories')
        <div class="grid gap-4 lg:grid-cols-3">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-1">
                <h2 class="font-semibold">{{ $editingId ? 'Edit category' : 'New category' }}</h2>
                <form wire:submit.prevent="saveCategory" class="mt-4 grid gap-4">
                    <div><label class="text-sm font-medium">Name</label><input wire:model="catName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                    <div><label class="text-sm font-medium">Parent category</label>
                        <select wire:model="catParentId" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                            <option value="">None (top level)</option>
                            @foreach($categories as $c)<option value="{{ $c->id }}" @if($editingId === $c->id) disabled @endif>{{ $c->name }}</option>@endforeach
                        </select>
                    </div>
                    <div><label class="text-sm font-medium">Description</label><textarea wire:model="catDescription" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
                    <div><label class="text-sm font-medium">Sort order</label><input type="number" wire:model="catSort" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="catActive"> Active</label>
                    <div class="flex gap-2">
                        <button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">{{ $editingId ? 'Save changes' : 'Create category' }}</button>
                        <button type="button" wire:click="resetForm" class="rounded-lg border border-slate-300 px-4 py-2.5">Clear</button>
                    </div>
                </form>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
                <h2 class="font-semibold">Categories</h2>
                <table class="mt-3 w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th class="py-2">Name</th><th>Parent</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    @forelse($categories as $c)
                        <tr class="border-t border-slate-100">
                            <td class="py-2 font-medium">{{ $c->name }}</td>
                            <td>{{ $c->parent?->name ?? '—' }}</td>
                            <td>{{ $c->is_active ? 'Active' : 'Inactive' }}</td>
                            <td class="text-right"><button wire:click="editCategory({{ $c->id }})" class="text-sm text-slate-600 underline">Edit</button> <button wire:click="deleteCategory({{ $c->id }})" wire:confirm="Delete this category?" class="text-sm text-red-600 underline">Delete</button></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-4 text-slate-500">No categories yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if($tab === 'brands')
        <div class="grid gap-4 lg:grid-cols-3">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="font-semibold">New brand</h2>
                <form wire:submit.prevent="saveBrand" class="mt-4 grid gap-4">
                    <div><label class="text-sm font-medium">Name</label><input wire:model="brandName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                    <div><label class="text-sm font-medium">Description</label><textarea wire:model="brandDescription" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="brandActive"> Active</label>
                    <button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Create brand</button>
                </form>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
                <h2 class="font-semibold">Brands</h2>
                <table class="mt-3 w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th class="py-2">Name</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    @forelse($brands as $b)
                        <tr class="border-t border-slate-100">
                            <td class="py-2 font-medium">{{ $b->name }}</td>
                            <td>{{ $b->is_active ? 'Active' : 'Inactive' }}</td>
                            <td class="text-right"><button wire:click="deleteBrand({{ $b->id }})" wire:confirm="Delete this brand?" class="text-sm text-red-600 underline">Delete</button></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="py-4 text-slate-500">No brands yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if($tab === 'units')
        <div class="grid gap-4 lg:grid-cols-3">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="font-semibold">New unit</h2>
                <p class="mt-1 text-sm text-slate-500">Define conversions to a base unit, e.g. 1 carton = 24 pcs, or 1 kg = 1000 g.</p>
                <form wire:submit.prevent="saveUnit" class="mt-4 grid gap-4">
                    <div><label class="text-sm font-medium">Name</label><input wire:model="unitName" placeholder="Carton" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                    <div><label class="text-sm font-medium">Symbol</label><input wire:model="unitSymbol" placeholder="ctn" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                    <div><label class="text-sm font-medium">Base unit (optional)</label>
                        <select wire:model="unitBaseId" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                            <option value="">None — this is a base unit</option>
                            @foreach($units as $u)<option value="{{ $u->id }}">{{ $u->name }} ({{ $u->symbol }})</option>@endforeach
                        </select>
                    </div>
                    <div><label class="text-sm font-medium">Conversion factor (in base units)</label><input type="number" step="0.0001" wire:model="unitFactor" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="unitActive"> Active</label>
                    <button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Create unit</button>
                </form>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
                <h2 class="font-semibold">Units</h2>
                <table class="mt-3 w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th class="py-2">Name</th><th>Symbol</th><th>Converts to</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    @forelse($units as $u)
                        <tr class="border-t border-slate-100">
                            <td class="py-2 font-medium">{{ $u->name }}</td>
                            <td>{{ $u->symbol }}</td>
                            <td>{{ $u->baseUnit ? $u->conversion_factor.' × '.$u->baseUnit->name : 'Base unit' }}</td>
                            <td>{{ $u->is_active ? 'Active' : 'Inactive' }}</td>
                            <td class="text-right"><button wire:click="deleteUnit({{ $u->id }})" wire:confirm="Delete this unit?" class="text-sm text-red-600 underline">Delete</button></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-4 text-slate-500">No units yet. Products default to pcs.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
