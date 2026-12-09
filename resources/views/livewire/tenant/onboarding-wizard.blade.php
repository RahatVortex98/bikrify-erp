<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-4 flex gap-2">
        @for($i = 1; $i <= 9; $i++)
            <button wire:click="goToStep({{ $i }})" class="flex-1 rounded-lg px-2 py-2 text-xs font-semibold {{ $step === $i ? 'bg-[#0F1E3A] text-white' : 'bg-white text-slate-600 border border-slate-200' }}">Step {{ $i }}</button>
        @endfor
    </div>
    <p class="mb-4 text-sm text-slate-500">Step {{ $step }} of 9 · {{ $tenant->name }} · Progress is saved at each step. You can leave and resume later.</p>

    <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
    @if($step === 1)
        <h2 class="text-lg font-bold">1 · Company information</h2>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Business name</label><input wire:model="businessName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Phone</label><input wire:model="phone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">City</label><input wire:model="city" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Country</label><input wire:model="country" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Tax / VAT ID (if applicable)</label><input wire:model="taxId" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Address</label><input wire:model="address" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
        </div>
        <button wire:click="saveStep" class="mt-4 rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Save &amp; continue</button>
    @elseif($step === 2)
        <h2 class="text-lg font-bold">2 · Industry selection</h2>
        <p class="mt-1 text-sm text-slate-500">Your primary industry configures product fields and workflows. Hybrid industries add capabilities only where your package entitles them.</p>
        <div class="mt-4"><label class="text-sm font-medium">Primary industry</label><select wire:model="industrySlug" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Select</option>@foreach($profiles as $p)<option value="{{ $p->slug }}">{{ $p->name }}</option>@endforeach</select></div>
        <p class="mt-4 text-sm font-medium">Additional (hybrid) industries</p>
        <div class="mt-2 flex flex-wrap gap-2">@foreach($profiles as $p)<label class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm"><input type="checkbox" wire:model="hybridSlugs" value="{{ $p->slug }}"> {{ $p->name }}</label>@endforeach</div>
        <button wire:click="saveStep" class="mt-4 rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Save &amp; continue</button>
    @elseif($step === 3)
        <h2 class="text-lg font-bold">3 · Branch</h2>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Main branch name</label><input wire:model="branchName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Branch phone</label><input wire:model="branchPhone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Branch city</label><input wire:model="branchCity" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Branch address</label><input wire:model="branchAddress" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div class="sm:col-span-2"><label class="text-sm font-medium">Add another branch (optional, subject to package branch limit)</label><input wire:model="newBranchName" placeholder="Branch name, or leave blank" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
        </div>
        <button wire:click="saveStep" class="mt-4 rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Save &amp; continue</button>
    @elseif($step === 4)
        <h2 class="text-lg font-bold">4 · Warehouse</h2>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Main warehouse name</label><input wire:model="warehouseName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Add another warehouse (optional)</label><input wire:model="newWarehouseName" placeholder="Warehouse name, or leave blank" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
        </div>
        <button wire:click="saveStep" class="mt-4 rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Save &amp; continue</button>
    @elseif($step === 5)
        <h2 class="text-lg font-bold">5 · Currency &amp; financial settings</h2>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Currency</label><select wire:model="currency" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option>BDT</option><option>USD</option><option>EUR</option><option>INR</option></select></div>
            <div><label class="text-sm font-medium">Timezone</label><select wire:model="timezone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option>Asia/Dhaka</option><option>Asia/Kolkata</option><option>UTC</option></select></div>
            <div><label class="text-sm font-medium">Default tax (%)</label><input type="number" step="0.01" wire:model="defaultTaxPercent" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Invoice prefix</label><input wire:model="invoicePrefix" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
        </div>
        <button wire:click="saveStep" class="mt-4 rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Save &amp; continue</button>
    @elseif($step === 6)
        <h2 class="text-lg font-bold">6 · Products</h2>
        <p class="mt-1 text-sm text-slate-500">Add products now, or skip — full catalog, variants and imports arrive in Phase 3. Opening stock balances arrive with Phase 3 inventory.</p>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Product name</label><input wire:model="productName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">SKU</label><input wire:model="productSku" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Selling price</label><input type="number" step="0.01" wire:model="productSellingPrice" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Purchase price</label><input type="number" step="0.01" wire:model="productPurchasePrice" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Unit</label><input wire:model="productUnit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
        </div>
        <div class="mt-4 flex gap-2"><button wire:click="addProduct" class="rounded-lg border border-slate-300 px-4 py-2.5">Add product</button><button wire:click="saveStep" class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Continue</button></div>
        <ul class="mt-4 space-y-1 text-sm">@foreach($products as $p)<li>{{ $p->name }} — ৳{{ number_format($p->selling_price, 2) }}</li>@endforeach</ul>
    @elseif($step === 7)
        <h2 class="text-lg font-bold">7 · Customers</h2>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Customer name</label><input wire:model="customerName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Phone</label><input wire:model="customerPhone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Email</label><input wire:model="customerEmail" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Credit limit</label><input type="number" step="0.01" wire:model="customerCreditLimit" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
        </div>
        <div class="mt-4 flex gap-2"><button wire:click="addCustomer" class="rounded-lg border border-slate-300 px-4 py-2.5">Add customer</button><button wire:click="saveStep" class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Continue</button></div>
        <ul class="mt-4 space-y-1 text-sm">@foreach($customers as $c)<li>{{ $c->name }} — {{ $c->phone }}</li>@endforeach</ul>
    @elseif($step === 8)
        <h2 class="text-lg font-bold">8 · Suppliers</h2>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Supplier name</label><input wire:model="supplierName" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Phone</label><input wire:model="supplierPhone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Email</label><input wire:model="supplierEmail" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
        </div>
        <div class="mt-4 flex gap-2"><button wire:click="addSupplier" class="rounded-lg border border-slate-300 px-4 py-2.5">Add supplier</button><button wire:click="saveStep" class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Continue</button></div>
        <ul class="mt-4 space-y-1 text-sm">@foreach($suppliers as $s)<li>{{ $s->name }} — {{ $s->phone }}</li>@endforeach</ul>
    @elseif($step === 9)
        <h2 class="text-lg font-bold">9 · Users &amp; roles</h2>
        <p class="mt-1 text-sm text-slate-500">Invite team members by email. They register with the invited email and join this business with the chosen role. Invitations expire in 7 days.</p>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div><label class="text-sm font-medium">Invite email</label><input wire:model="inviteEmail" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
            <div><label class="text-sm font-medium">Role</label><select wire:model="inviteRole" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="manager">Manager</option><option value="cashier">Cashier</option><option value="staff">Staff</option></select></div>
        </div>
        <button wire:click="sendInvite" class="mt-4 rounded-lg border border-slate-300 px-4 py-2.5">Create invitation</button>
        @if($lastInviteUrl)<p class="mt-3 break-all rounded-lg bg-slate-50 px-3 py-2 text-sm">Invitation link (shown once): <a class="font-semibold text-[#0F1E3A]" href="{{ $lastInviteUrl }}">{{ $lastInviteUrl }}</a></p>@endif
        <h3 class="mt-6 font-semibold">Team</h3>
        <ul class="mt-2 space-y-1 text-sm">@foreach($team as $u)<li>{{ $u->name }} — {{ $u->email }} ({{ $u->role }})</li>@endforeach</ul>
        <h3 class="mt-4 font-semibold">Pending invitations</h3>
        <ul class="mt-2 space-y-1 text-sm">@foreach($invitations as $inv)<li>{{ $inv->email }} ({{ $inv->role }}) — expires {{ $inv->expires_at->format('d M Y') }}{{ $inv->accepted_at ? ' · accepted' : '' }}</li>@endforeach</ul>
        <button wire:click="finish" class="mt-6 rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Finish onboarding → Dashboard</button>
    @endif
    </div>
</div>
