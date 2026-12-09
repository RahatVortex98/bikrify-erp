<div>
@if($message)<p class="mb-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror
<div class="max-w-xl rounded-xl border border-slate-200 bg-white p-5 shadow-sm space-y-3">
<div><p class="font-semibold">Working days</p><div class="mt-2 flex flex-wrap gap-3 text-sm">
@foreach(['0' => 'Sunday', '1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday', '6' => 'Saturday'] as $v => $label)
<label class="flex items-center gap-1"><input type="checkbox" wire:model="workingDays" value="{{ $v }}"> {{ $label }}</label>
@endforeach
</div>@error('working_days')<p class="text-sm text-red-600">{{ $message }}</p>@enderror</div>
<div><label class="text-sm font-semibold">Shift start</label><input wire:model="shiftStart" type="time" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-semibold">Late threshold (minutes beyond shift start before a late counts toward deduction)</label><input wire:model="lateThreshold" type="number" min="0" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-semibold">Lates per deduction day (0 disables late deductions)</label><input wire:model="latesPerDeduction" type="number" min="0" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-semibold">Advance recovery cap (% of net-before-recovery)</label><input wire:model="recoveryCap" type="number" min="0" max="100" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<button wire:click="save" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Save HR settings</button>
</div>
</div>
