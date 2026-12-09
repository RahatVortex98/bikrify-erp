<div>
<div class="grid grid-cols-2 gap-4 md:grid-cols-5">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Open orders</p><p class="text-2xl font-bold">{{ $openOrders }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Completed orders</p><p class="text-2xl font-bold">{{ $completedOrders }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Open plans</p><p class="text-2xl font-bold">{{ $plans }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Pending QC</p><p class="text-2xl font-bold">{{ $pendingQc }}</p></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">WIP value (open orders)</p><p class="text-2xl font-bold">৳{{ number_format((float) $wip, 2) }}</p></div>
</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm mt-4"><h2 class="font-semibold">Recent production orders</h2><table class="mt-2 w-full text-sm"><tbody>@foreach($recentOrders as $o)<tr class="border-t"><td class="py-1">{{ $o->reference }}</td><td>{{ $o->product->name }}</td><td>{{ (float) $o->produced_quantity }} / {{ (float) $o->planned_quantity }}</td><td>{{ $o->status }}</td></tr>@endforeach</tbody></table></div>
<div class="mt-3 flex gap-4 text-sm"><a class="underline" href="{{ route('app.manufacturing.boms') }}">BOMs</a><a class="underline" href="{{ route('app.manufacturing.plans') }}">Plans</a><a class="underline" href="{{ route('app.manufacturing.orders') }}">Orders</a><a class="underline" href="{{ route('app.manufacturing.quality') }}">Quality</a><a class="underline" href="{{ route('app.manufacturing.reports') }}">Reports</a></div>
</div>