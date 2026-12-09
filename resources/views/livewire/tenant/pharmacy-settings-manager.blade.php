<div>
@if($message)<p class="mb-3 rounded bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{{ $message }}</p>@endif
@error('settings')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<div class="grid gap-3 md:grid-cols-2">
<label class="text-sm">Expiry warning window (days)<input type="number" wire:model="expiryWarningDays" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
<label class="text-sm">Default prescription validity (days)<input type="number" wire:model="prescriptionValidityDays" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></label>
</div>
<button wire:click="save" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm text-white">Save settings</button>
<p class="mt-2 text-sm text-slate-500">Dates use the Asia/Dhaka timezone. A batch expiring today is still sellable today; it becomes expired the next day.</p>
</div>
</div>
