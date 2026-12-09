<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <div class="mt-3 grid gap-4 lg:grid-cols-2">
        <form wire:submit="createAccount" class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">Create account</h2>
            <div class="mt-3 space-y-2">
                <input wire:model="code" placeholder="Code (e.g. 1015)" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input wire:model="name" placeholder="Account name" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <select wire:model="type" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="asset">Asset</option><option value="liability">Liability</option><option value="equity">Equity</option><option value="income">Income</option><option value="expense">Expense</option>
                </select>
                <select wire:model="parent_id" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">No parent account</option>
                    @foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }} ({{ $a->type }})</option>@endforeach
                </select>
                <input wire:model="description" placeholder="Description (optional)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            <button type="submit" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create account</button>
        </form>
        <form wire:submit="saveMapping" class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">Account mappings</h2>
            <p class="mt-1 text-slate-500">Automatic postings use these accounts. Changing a mapping affects future postings only — posted entries never change.</p>
            <div class="mt-3 space-y-2">
                <select wire:model="mappingKey" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Choose a mapping…</option>
                    @foreach($mappingKeys as $key)<option value="{{ $key }}">{{ $key }}</option>@endforeach
                </select>
                <select wire:model="mappingAccountId" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                    <option value="">Choose an account…</option>
                    @foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }}</option>@endforeach
                </select>
            </div>
            <button type="submit" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Save mapping</button>
            <ul class="mt-3 space-y-0.5 text-xs text-slate-500">
                @foreach($mappings as $m)<li>{{ $m->key }} → {{ $m->account?->code }} {{ $m->account?->name }}</li>@endforeach
            </ul>
        </form>
    </div>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Chart of accounts</h2>
        <table class="mt-3 w-full text-left">
            <thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Code</th><th>Name</th><th>Type</th><th>Normal</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach($accounts as $a)
                <tr class="border-t border-slate-100">
                    <td class="py-1.5 font-mono">{{ $a->code }}</td>
                    <td>@if($a->parent_id)&nbsp;&nbsp;↳ @endif{{ $a->name }} @if($a->is_system)<span class="text-xs text-slate-400">(system)</span>@endif</td>
                    <td>{{ $a->type }}</td><td>{{ $a->normal_balance }}</td>
                    <td>{{ $a->is_active ? 'Active' : 'Inactive' }}</td>
                    <td class="text-right">
                        <button type="button" wire:click="startEdit({{ $a->id }})" class="rounded border border-slate-300 px-2 py-0.5">Edit</button>
                        @if(!$a->is_system)<button type="button" wire:click="deleteAccount({{ $a->id }})" class="rounded border border-red-200 px-2 py-0.5 text-red-700">Delete</button>@endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @if($editId)
            <div class="mt-4 rounded-lg border border-slate-200 p-4">
                <h3 class="font-semibold">Edit account</h3>
                <div class="mt-2 flex flex-wrap gap-2">
                    <input wire:model="editName" class="rounded-lg border border-slate-300 px-3 py-2">
                    <input wire:model="editDescription" placeholder="Description" class="rounded-lg border border-slate-300 px-3 py-2">
                    <label class="flex items-center gap-1"><input type="checkbox" wire:model="editActive"> Active</label>
                    <button type="button" wire:click="saveEdit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Save</button>
                    <button type="button" wire:click="$set('editId', null)" class="rounded-lg border border-slate-300 px-4 py-2">Cancel</button>
                </div>
            </div>
        @endif
    </div>
</div>
