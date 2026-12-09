<div>
<div class="flex gap-3">
<input type="date" wire:model.live="from" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
<input type="date" wire:model.live="to" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
<select wire:model.live="branchId" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All branches</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
<label class="text-sm">Expiry warning (days)<input type="number" wire:model.live="warningDays" class="w-20 rounded-lg border border-slate-300 px-2 py-2 text-sm"></label>
</div>
<div class="mt-3 flex gap-4 text-sm">
<a class="underline" href="{{ route('app.pharmacy.export', ['report' => 'batch-stock']) }}">CSV: batch stock</a>
<a class="underline" href="{{ route('app.pharmacy.export', ['report' => 'expiry']) }}">CSV: expiry</a>
<a class="underline" href="{{ route('app.pharmacy.export', ['report' => 'medicine-sales']) }}">CSV: medicine sales</a>
<a class="underline" href="{{ route('app.pharmacy.export', ['report' => 'dispensing']) }}">CSV: dispensing</a>
</div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Batch-wise stock</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Batch</th><th>Product</th><th>Status</th><th>Expiry</th><th class="text-right">Qty</th><th class="text-right">Usable</th></tr></thead><tbody>
@foreach($batchStock as $row)<tr class="border-t"><td class="py-1">{{ $row['batch']->batch_number }}</td><td>{{ $row['product']->name }}</td><td>{{ $row['status'] }}</td><td>{{ $row['batch']->expiry_date?->toDateString() ?? '—' }}</td><td class="text-right">{{ $row['quantity'] }}</td><td class="text-right">{{ $row['usable'] }}</td></tr>@endforeach
</tbody></table></div>
<div class="mt-4 grid gap-4 md:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Near-expiry &amp; expired</h2><table class="mt-2 w-full text-sm"><tbody>
@foreach($nearExpiry as $row)<tr class="border-t"><td class="py-1">{{ $row['batch']->batch_number }}</td><td>{{ $row['product']->name }}</td><td>{{ $row['batch']->expiry_date?->toDateString() }}</td><td>{{ $row['stock']['available'] }}</td></tr>@endforeach
@foreach($expired as $row)<tr class="border-t text-red-700"><td class="py-1">{{ $row['batch']->batch_number }}</td><td>{{ $row['product']->name }}</td><td>{{ $row['batch']->expiry_date?->toDateString() }}</td><td>{{ $row['stock']['available'] }}</td></tr>@endforeach
</tbody></table></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Recalled &amp; quarantined</h2><table class="mt-2 w-full text-sm"><tbody>
@foreach($recalled as $row)<tr class="border-t"><td class="py-1">{{ $row['batch']->batch_number }}</td><td>{{ $row['product']->name }}</td><td>Recalled</td><td>{{ $row['stock']['available'] }}</td></tr>@endforeach
@foreach($quarantined as $row)<tr class="border-t"><td class="py-1">{{ $row['batch']->batch_number }}</td><td>{{ $row['product']->name }}</td><td>Quarantined</td><td>{{ $row['stock']['available'] }}</td></tr>@endforeach
</tbody></table></div>
</div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Medicine sales &amp; profitability (revenue − COGS from cost snapshots)</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Medicine</th><th>Generic</th><th class="text-right">Qty</th><th class="text-right">Revenue</th><th class="text-right">COGS</th><th class="text-right">Gross profit</th></tr></thead><tbody>
@foreach($medicineSales as $row)<tr class="border-t"><td class="py-1">{{ $row['product']->name }}</td><td>{{ $row['generic_name'] ?? '—' }}</td><td class="text-right">{{ $row['quantity'] }}</td><td class="text-right">{{ number_format($row['revenue'], 2) }}</td><td class="text-right">{{ number_format($row['cogs'], 2) }}</td><td class="text-right">{{ number_format($row['gross_profit'], 2) }}</td></tr>@endforeach
</tbody></table>
<h3 class="mt-4 font-semibold text-sm">Generic-wise sales</h3>
<table class="mt-1 w-full text-sm"><tbody>@foreach($genericSales as $row)<tr class="border-t"><td class="py-1">{{ $row['generic_name'] }}</td><td class="text-right">{{ $row['quantity'] }}</td><td class="text-right">{{ number_format($row['revenue'], 2) }}</td></tr>@endforeach</tbody></table></div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Dispensing history</h2>
<table class="mt-2 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Prescription</th><th>Patient</th><th>Medicine</th><th>Batch</th><th>Qty</th><th>Invoice</th></tr></thead><tbody>
@foreach($dispensings as $d)<tr class="border-t"><td class="py-1">{{ $d->prescription->reference }}</td><td>{{ $d->prescription->patient_name }}</td><td>{{ $d->item->product->name }}</td><td>{{ $d->batch?->batch_number ?? '—' }}</td><td>{{ $d->quantity }}</td><td>{{ $d->sale->invoice_no }}</td></tr>@endforeach
</tbody></table></div>
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Partial prescriptions</h2>
<table class="mt-2 w-full text-sm"><tbody>@foreach($partialPrescriptions as $rx)<tr class="border-t"><td class="py-1">{{ $rx->reference }}</td><td>{{ $rx->patient_name }}</td><td>{{ $rx->status }}</td></tr>@endforeach</tbody></table>
<h3 class="mt-4 font-semibold text-sm">Supplier medicine purchases</h3>
<table class="mt-1 w-full text-sm"><tbody>@foreach($purchases as $ri)<tr class="border-t"><td class="py-1">{{ $ri->receipt->purchase->supplier->name ?? '' }}</td><td>{{ $ri->purchaseItem->product->name ?? '' }}</td><td>Batch {{ $ri->batch?->batch_number ?? '—' }}</td><td>{{ $ri->quantity }}</td></tr>@endforeach</tbody></table>
<h3 class="mt-4 font-semibold text-sm">Quarantine &amp; recall audit</h3>
<table class="mt-1 w-full text-sm"><tbody>@foreach($quarantineAudit as $log)<tr class="border-t"><td class="py-1">{{ $log->created_at?->toDateTimeString() }}</td><td>{{ $log->action }}</td></tr>@endforeach</tbody></table></div>
</div>
