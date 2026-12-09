<div>
    @if($message)<div class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $message }}</div>@endif
    @if($errors->any())<div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif

    <div class="mb-4 flex flex-wrap items-center gap-3">
        <p class="text-sm text-slate-500">{{ $productCount }} of {{ $productLimit }} products used on your package.</p>
        <a href="{{ route('app.products.export') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium">Export CSV</a>
        <button wire:click="newProduct" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">New product</button>
    </div>

    @if($canImport)
        <div class="mb-4 rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <h2 class="font-semibold">Import products (CSV)</h2>
            <p class="mt-1 text-sm text-slate-500">Columns: name, sku, barcode, category, brand, unit, purchase_price, selling_price, wholesale_price, tax_percent, min_stock, reorder_level, status, product_type. The import is all-or-nothing: one bad row rolls the whole file back.</p>
            @if($importResult)<p class="mt-2 text-sm text-emerald-700">{{ $importResult }}</p>@endif
            @if($importErrors)
                <ul class="mt-2 list-disc pl-5 text-sm text-red-700">
                    @foreach($importErrors as $err)<li>{{ $err }}</li>@endforeach
                </ul>
            @endif
            <form wire:submit.prevent="importProducts" class="mt-3 flex flex-wrap items-center gap-2">
                <input type="file" wire:model="importFile" accept=".csv,.txt" class="text-sm">
                <button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Import</button>
            </form>
        </div>
    @endif

    @if($showForm)
        <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold">{{ $editingId ? 'Edit product' : 'New product' }}</h2>
            <form wire:submit.prevent="save" class="mt-4 grid gap-4 sm:grid-cols-3">
                <div><label class="text-sm font-medium">Name *</label><input wire:model="name" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">SKU</label><input wire:model="sku" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Barcode</label><input wire:model="barcode" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div class="sm:col-span-3"><label class="text-sm font-medium">Description</label><textarea wire:model="description" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></div>
                <div><label class="text-sm font-medium">Category</label>
                    <select wire:model="category_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">None</option>@foreach($categories as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
                </div>
                <div><label class="text-sm font-medium">Brand</label>
                    <select wire:model="brand_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">None</option>@foreach($brands as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
                </div>
                <div><label class="text-sm font-medium">Unit</label>
                    <select wire:model="unit_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Default (pcs)</option>@foreach($units as $u)<option value="{{ $u->id }}">{{ $u->name }} ({{ $u->symbol }})</option>@endforeach</select>
                </div>
                <div><label class="text-sm font-medium">Purchase price (BDT)</label><input type="number" step="0.01" wire:model="purchase_price" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Selling price (BDT)</label><input type="number" step="0.01" wire:model="selling_price" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Wholesale price (BDT)</label><input type="number" step="0.01" wire:model="wholesale_price" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Tax %</label><input type="number" step="0.01" wire:model="tax_percent" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Min stock</label><input type="number" step="0.001" wire:model="min_stock" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Reorder level</label><input type="number" step="0.001" wire:model="reorder_level" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div><label class="text-sm font-medium">Type</label>
                    <select wire:model="product_type" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="standard">Standard</option><option value="bundle">Bundle / composite</option></select>
                </div>
                <div><label class="text-sm font-medium">Status</label>
                    <select wire:model="status" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option value="active">Active</option><option value="inactive">Inactive</option><option value="draft">Draft</option></select>
                </div>
                <div><label class="text-sm font-medium">Manufacturer</label><input wire:model="manufacturer" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                <div class="sm:col-span-3 flex flex-wrap gap-4">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="is_perishable"> Perishable</label>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="weight_based"> Weight-based</label>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="track_batch"> Track batches &amp; expiry</label>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="track_serial"> Track serial numbers</label>
                </div>

                @if(in_array('prescription_records', $behaviours))
                    <div class="sm:col-span-3 rounded-lg border border-violet-200 bg-violet-50 p-4">
                        <p class="font-semibold text-violet-900">Pharmacy attributes</p>
                        <div class="mt-3 grid gap-4 sm:grid-cols-3">
                            <div><label class="text-sm font-medium">Generic name</label><input wire:model="generic_name" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                            <div><label class="text-sm font-medium">Strength</label><input wire:model="strength" placeholder="500 mg" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                            <div><label class="text-sm font-medium">Dosage form</label><input wire:model="dosage_form" placeholder="Tablet" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
                        </div>
                        <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" wire:model="requires_prescription"> Requires prescription record</label>
                        <p class="mt-2 text-xs text-violet-800">Record-keeping only. Bikrify ERP does not provide medical advice or validate regulatory compliance.</p>
                    </div>
                @endif

                @if(in_array('serial_tracked', $behaviours) || in_array('warranty', $behaviours))
                    <div class="sm:col-span-3">
                        <label class="text-sm font-medium">Warranty (months)</label>
                        <input type="number" wire:model="warranty_months" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 sm:max-w-xs">
                    </div>
                @endif

                @if(in_array('raw_materials', $behaviours) || in_array('bom', $behaviours))
                    <div class="sm:col-span-3">
                        <label class="text-sm font-medium">Manufacturing classification</label>
                        <select wire:model="classification" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 sm:max-w-xs">
                            <option value="finished_goods">Finished goods</option>
                            <option value="raw_material">Raw material</option>
                            <option value="packaging">Packaging</option>
                            <option value="consumable">Consumable</option>
                        </select>
                        <p class="mt-1 text-xs text-slate-500">Full BOM and production planning arrive in Phase 8; this classification is the foundation.</p>
                    </div>
                @endif

                <div class="sm:col-span-3">
                    <div class="flex items-center justify-between">
                        <p class="font-semibold">Variants (size / color / model)</p>
                        <button type="button" wire:click="addVariantRow" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Add variant</button>
                    </div>
                    @foreach($variants as $i => $v)
                        <div class="mt-2 grid gap-2 rounded-lg border border-slate-200 p-3 sm:grid-cols-6">
                            <input wire:model="variants.{{ $i }}.name" placeholder="Variant name" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input wire:model="variants.{{ $i }}.size" placeholder="Size" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input wire:model="variants.{{ $i }}.color" placeholder="Color" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input wire:model="variants.{{ $i }}.model" placeholder="Model" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input wire:model="variants.{{ $i }}.sku" placeholder="Variant SKU" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input wire:model="variants.{{ $i }}.barcode" placeholder="Variant barcode" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input type="number" step="0.01" wire:model="variants.{{ $i }}.purchase_price" placeholder="Cost" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input type="number" step="0.01" wire:model="variants.{{ $i }}.selling_price" placeholder="Price" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input type="number" step="0.01" wire:model="variants.{{ $i }}.wholesale_price" placeholder="Wholesale" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input type="number" step="0.001" wire:model="variants.{{ $i }}.min_stock" placeholder="Min stock" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <select wire:model="variants.{{ $i }}.status" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="active">Active</option><option value="inactive">Inactive</option></select>
                            <button type="button" wire:click="removeVariantRow({{ $i }})" class="text-sm text-red-600 underline">Remove</button>
                        </div>
                    @endforeach
                </div>

                <div class="sm:col-span-3">
                    <div class="flex items-center justify-between">
                        <p class="font-semibold">Tiered / wholesale pricing</p>
                        <button type="button" wire:click="addTierRow" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Add tier</button>
                    </div>
                    @foreach($tiers as $i => $t)
                        <div class="mt-2 flex flex-wrap gap-2">
                            <input type="number" step="0.001" wire:model="tiers.{{ $i }}.min_quantity" placeholder="Min quantity" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <input type="number" step="0.01" wire:model="tiers.{{ $i }}.price" placeholder="Price (BDT)" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <button type="button" wire:click="removeTierRow({{ $i }})" class="text-sm text-red-600 underline">Remove</button>
                        </div>
                    @endforeach
                </div>

                @if($product_type === 'bundle')
                    <div class="sm:col-span-3">
                        <div class="flex items-center justify-between">
                            <p class="font-semibold">Bundle components</p>
                            <button type="button" wire:click="addBundleRow" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Add component</button>
                        </div>
                        @foreach($bundleComponents as $i => $c)
                            <div class="mt-2 flex flex-wrap gap-2">
                                <select wire:model="bundleComponents.{{ $i }}.component_product_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                    <option value="">Select product</option>
                                    @foreach($allProducts as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach
                                </select>
                                <select wire:model="bundleComponents.{{ $i }}.component_variant_id" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                    <option value="0">Whole product</option>
                                    @foreach(($variantOptions[$c['component_product_id']] ?? []) as $v)<option value="{{ $v->id }}">{{ $v->name }}</option>@endforeach
                                </select>
                                <input type="number" step="0.0001" wire:model="bundleComponents.{{ $i }}.quantity" placeholder="Quantity" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                <button type="button" wire:click="removeBundleRow({{ $i }})" class="text-sm text-red-600 underline">Remove</button>
                            </div>
                        @endforeach
                    </div>
                @endif

                <div class="sm:col-span-3 grid gap-4 sm:grid-cols-2">
                    <div><label class="text-sm font-medium">Primary image</label><input type="file" wire:model="photo" accept="image/*" class="mt-1 block w-full text-sm"></div>
                    <div><label class="text-sm font-medium">Gallery images</label><input type="file" wire:model="gallery" accept="image/*" multiple class="mt-1 block w-full text-sm"></div>
                </div>

                <div class="flex gap-2 sm:col-span-3">
                    <button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">{{ $editingId ? 'Save changes' : 'Create product' }}</button>
                    <button type="button" wire:click="$set('showForm', false)" class="rounded-lg border border-slate-300 px-4 py-2.5">Cancel</button>
                </div>
            </form>
        </div>
    @endif

    <div class="mb-4 flex flex-wrap gap-2">
        <input wire:model.live="search" placeholder="Search name, SKU or barcode" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select wire:model.live="categoryFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All categories</option>@foreach($categories as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
        <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm"><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option><option value="draft">Draft</option></select>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Product</th><th>SKU / Barcode</th><th>Category</th><th>Brand</th><th class="text-right">Price</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse($products as $p)
                <tr class="border-t border-slate-100">
                    <td class="py-2">
                        <span class="font-medium">{{ $p->name }}</span>
                        @if($p->variants->isNotEmpty())
                            <span class="text-slate-500">({{ $p->variants->count() }} variants)</span>
                        @endif
                        @if($p->track_batch)<span class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800">Batch</span>@endif
                        @if($p->track_serial)<span class="ml-1 rounded bg-sky-100 px-1.5 py-0.5 text-xs text-sky-800">Serial</span>@endif
                    </td>
                    <td>{{ $p->sku ?? '—' }} / {{ $p->barcode ?? '—' }}</td>
                    <td>{{ $p->category?->name ?? '—' }}</td>
                    <td>{{ $p->brandName() ?? '—' }}</td>
                    <td class="text-right">৳{{ number_format((float) $p->selling_price, 2) }}</td>
                    <td>{{ ucfirst($p->status) }}</td>
                    <td class="text-right whitespace-nowrap">
                        <button wire:click="editProduct({{ $p->id }})" class="text-slate-600 underline">Edit</button>
                        <button wire:click="archiveProduct({{ $p->id }})" wire:confirm="Archive this product?" class="ml-2 text-slate-600 underline">Archive</button>
                        <button wire:click="deleteProduct({{ $p->id }})" wire:confirm="Delete this product? This is blocked if it has any stock history." class="ml-2 text-red-600 underline">Delete</button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="py-4 text-slate-500">No products yet. Create your first product above.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $products->links() }}</div>
    </div>
</div>
