<div>
<div class="flex flex-wrap items-center gap-2">
<select wire:model.live="report" class="rounded-lg border border-slate-300 px-3 py-2"><option value="orders">Orders</option><option value="boms">BOMs</option><option value="plans">Plans</option><option value="consumption">Consumption</option><option value="shortage">Shortage</option><option value="production">Production</option><option value="cost">Cost &amp; variance</option><option value="wastage">Wastage &amp; scrap</option><option value="qc">Quality</option><option value="rework">Rework</option><option value="branch">Branch-wise</option></select>
<a class="underline text-sm" href="{{ route('app.manufacturing.export', ['report' => in_array($report, ['orders','consumption','production','cost','qc','shortage']) ? $report : 'orders']) }}">Download CSV</a></div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm mt-4"><table class="w-full text-sm"><thead><tr class="text-left text-slate-500">@if(!empty($data['rows']))@foreach(array_keys($data['rows'][0]) as $h)<th class="pr-3">{{ $h }}</th>@endforeach@endif</tr></thead><tbody>
@foreach($data['rows'] ?? [] as $row)<tr class="border-t">@foreach($row as $v)<td class="py-1 pr-3">{{ is_array($v) ? json_encode($v) : $v }}</td>@endforeach</tr>@endforeach</tbody></table>
@if(isset($data['by_status']))<p class="mt-2 text-sm">By status: {{ json_encode($data['by_status']) }}</p>@endif
@if(isset($data['totals']))<p class="mt-2 text-sm">Totals: {{ json_encode($data['totals']) }}</p>@endif
@error('report')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror</div>
</div>