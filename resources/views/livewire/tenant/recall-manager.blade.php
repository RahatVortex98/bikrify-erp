<div>
@if($message)<p class="mb-3 rounded bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">New batch recall</h2>
<div class="mt-3 grid gap-3 md:grid-cols-3">
<label class="text-sm">Product<select wire:model="productId" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">All products…</option>@foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></label>
<label class="text-sm">Batch number<input wire:model="batchNumber" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Manufacturer<input wire:model="manufacturer" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Severity<select wire:model="severity" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option><option value="critical">Critical</option></select></label>
<label class="text-sm">Source<input wire:model="source" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="e.g. manufacturer notice"></label>
<label class="text-sm">Supporting document<input type="file" wire:model="document" class="mt-1 w-full text-sm"></label>
</div>
<label class="mt-3 block text-sm">Reason<textarea wire:model="reason" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></label>
<button wire:click="create" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm text-white">Create draft recall</button>
@error('reason')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Reference</th><th>Product</th><th>Batch</th><th>Severity</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($recalls as $r)<tr class="border-t"><td class="py-1">{{ $r->reference }}</td><td>{{ $r->product->name ?? '—' }}</td><td>{{ $r->batch_number ?? '—' }}</td><td>{{ $r->severity }}</td><td>{{ $r->status }}</td>
<td class="text-right">
@if($r->document_path)<a class="underline" href="{{ route('app.pharmacy.recall.document', $r) }}">Document</a>@endif
@if($r->status === 'draft') <button wire:click="transition({{ $r->id }}, 'submit')" class="underline">Submit</button>@endif
@if($r->status === 'submitted') <button wire:click="transition({{ $r->id }}, 'approve')" class="underline">Approve</button>@endif
@if($r->status === 'approved') <button wire:click="transition({{ $r->id }}, 'activate')" class="underline">Activate (blocks stock)</button>@endif
@if($r->status === 'active') <button wire:click="transition({{ $r->id }}, 'complete')" class="underline">Complete</button>@endif
@if(in_array($r->status, ['draft', 'submitted', 'approved'])) <button wire:click="transition({{ $r->id }}, 'cancel')" class="underline">Cancel</button>@endif
</td></tr>
@if($r->affected_stock_snapshot)<tr class="border-t text-slate-500"><td colspan="6" class="py-1">Affected stock at activation: @foreach($r->affected_stock_snapshot as $s)Batch {{ $s['batch_number'] }}: {{ $s['stock']['quantity'] }} on hand; @endforeach</td></tr>@endif
@endforeach
</tbody></table>{{ $recalls->links() }}
</div>
</div>
