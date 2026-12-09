<div>
@if($message)<p class="mb-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
@error('permission')<p class="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror
<div class="grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">New employee</h2>
<div class="mt-3 space-y-2">
<input wire:model="code" placeholder="Employee code" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="name" placeholder="Full name" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<select wire:model="branchId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select branch</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
<select wire:model="departmentId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">No department</option>@foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach</select>
<select wire:model="designationId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">No designation</option>@foreach($designations as $d)<option value="{{ $d->id }}">{{ $d->title }}</option>@endforeach</select>
<select wire:model="userId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">No linked user account</option>@foreach($users as $u)<option value="{{ $u->id }}">{{ $u->name }} ({{ $u->email }})</option>@endforeach</select>
<input wire:model="phone" placeholder="Phone" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="email" type="email" placeholder="Email" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="joiningDate" type="date" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<button wire:click="createEmployee" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create employee</button>
@error('employee_code')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
@error('employee')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
<h2 class="mt-6 font-semibold">New department</h2>
<div class="mt-2 flex gap-2"><input wire:model="deptName" placeholder="Department name" class="flex-1 rounded-lg border border-slate-300 px-3 py-2"><button wire:click="createDepartment" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Add</button></div>
<h2 class="mt-4 font-semibold">New designation</h2>
<div class="mt-2 flex gap-2"><input wire:model="desigTitle" placeholder="Title" class="flex-1 rounded-lg border border-slate-300 px-3 py-2"><select wire:model="desigDeptId" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">No department</option>@foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach</select><button wire:click="createDesignation" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Add</button></div>
</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Employees</h2>
<div class="mt-3 flex gap-2"><input wire:model.live="search" placeholder="Search name or code" class="flex-1 rounded-lg border border-slate-300 px-3 py-2"><select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option><option value="terminated">Terminated</option></select></div>
<table class="mt-3 w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-1">Code</th><th>Name</th><th>Branch</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($employees as $e)<tr class="border-t"><td class="py-1">{{ $e->employee_code }}</td><td>{{ $e->name }}</td><td>{{ $e->branch?->name }}</td><td>{{ $e->status }}</td><td class="text-right"><button wire:click="selectEmployee({{ $e->id }})" class="underline">View</button> @if($e->status==='active')<button wire:click="setStatus({{ $e->id }}, 'inactive')" class="underline">Deactivate</button>@else<button wire:click="setStatus({{ $e->id }}, 'active')" class="underline">Activate</button>@endif</td></tr>@endforeach
</tbody></table>
{{ $employees->links() }}
</div>
</div>
@if($selected)
<div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">{{ $selected->name }} — salary structures &amp; documents</h2>
<p class="text-sm text-slate-500">Structures are versioned by effective date. A structure used in a payroll run can never be edited; create a new one from a later date.</p>
<div class="mt-3 grid gap-4 lg:grid-cols-2">
<div>
<div class="space-y-2">
<input wire:model="structFrom" type="date" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="structTo" type="date" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<input wire:model="basicSalary" placeholder="Basic salary" class="w-full rounded-lg border border-slate-300 px-3 py-2">
@foreach($components as $i => $c)
<div class="flex gap-2"><select wire:model="components.{{ $i }}.kind" class="rounded-lg border border-slate-300 px-2 py-2"><option value="earning">Earning</option><option value="deduction">Deduction</option></select><input wire:model="components.{{ $i }}.name" placeholder="Component name" class="flex-1 rounded-lg border border-slate-300 px-3 py-2"><select wire:model="components.{{ $i }}.calculation" class="rounded-lg border border-slate-300 px-2 py-2"><option value="fixed">Fixed</option><option value="percent_of_basic">% of basic</option></select><input wire:model="components.{{ $i }}.amount" placeholder="Amount" class="w-28 rounded-lg border border-slate-300 px-3 py-2"></div>
@endforeach
<button wire:click="addComponentRow" class="underline text-sm">Add component</button>
<button wire:click="createStructure" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create structure</button>
@error('components')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
@error('effective_from')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
</div>
</div>
<div>
<ul class="space-y-1 text-sm">
@foreach($selected->salaryStructures as $s)<li class="border-b py-1">From {{ $s->effective_from->toDateString() }}@if($s->effective_to) to {{ $s->effective_to->toDateString() }}@else (current)@endif — basic ৳{{ number_format((float) $s->basic_salary, 2) }} ({{ $s->components->count() }} components)</li>@endforeach
</ul>
<h3 class="mt-4 font-semibold">Documents (private storage)</h3>
<ul class="space-y-1 text-sm">
@foreach($selected->documents as $doc)<li><a class="underline" href="{{ route('app.hr.document', $doc) }}">{{ $doc->name }}</a></li>@endforeach
</ul>
<div class="mt-2 space-y-2"><input wire:model="docName" placeholder="Document title" class="w-full rounded-lg border border-slate-300 px-3 py-2"><input type="file" wire:model="docFile" class="w-full"><button wire:click="uploadDocument" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Upload document</button></div>
</div>
</div>
</div>
@endif
</div>
