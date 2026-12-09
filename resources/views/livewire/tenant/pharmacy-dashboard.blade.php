<div>
<div class="grid grid-cols-2 gap-4 md:grid-cols-4">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Dispensable prescriptions</p><p class="text-2xl font-bold">{{ $verifiedCount }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Partially dispensed</p><p class="text-2xl font-bold">{{ $partialCount }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Near expiry batches</p><p class="text-2xl font-bold">{{ $nearExpiry }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Expired batches</p><p class="text-2xl font-bold">{{ $expired }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Quarantined batches</p><p class="text-2xl font-bold">{{ $quarantined }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Recalled batches</p><p class="text-2xl font-bold">{{ $recalled }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Active recalls</p><p class="text-2xl font-bold">{{ $activeRecalls }}</p></div>
</div>
<div class="mt-4 grid gap-4 md:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Recent prescriptions</h2><table class="mt-2 w-full text-sm"><tbody>@foreach($recentPrescriptions as $rx)<tr class="border-t"><td class="py-1">{{ $rx->reference }}</td><td>{{ $rx->patient_name }}</td><td>{{ $rx->status }}</td></tr>@endforeach</tbody></table></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-semibold">Recent recalls</h2><table class="mt-2 w-full text-sm"><tbody>@foreach($recentRecalls as $recall)<tr class="border-t"><td class="py-1">{{ $recall->reference }}</td><td>{{ $recall->batch_number ?? '—' }}</td><td>{{ $recall->status }}</td></tr>@endforeach</tbody></table></div>
</div>
<div class="mt-3 flex gap-4 text-sm"><a class="underline" href="{{ route('app.pharmacy.medicines') }}">Medicines</a><a class="underline" href="{{ route('app.pharmacy.batches') }}">Batches</a><a class="underline" href="{{ route('app.pharmacy.prescriptions') }}">Prescriptions</a><a class="underline" href="{{ route('app.pharmacy.dispense') }}">Dispense</a><a class="underline" href="{{ route('app.pharmacy.recalls') }}">Recalls</a><a class="underline" href="{{ route('app.pharmacy.reports') }}">Reports</a><a class="underline" href="{{ route('app.pharmacy.settings') }}">Settings</a></div>
</div>
