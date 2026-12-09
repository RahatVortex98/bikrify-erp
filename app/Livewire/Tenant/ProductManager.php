<?php

namespace App\Livewire\Tenant;

use App\Models\Brand;
use App\Models\Category;
use App\Models\IndustryProfile;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Tenant;
use App\Models\Unit;
use App\Services\EntitlementService;
use App\Services\ProductImportExportService;
use App\Services\ProductService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class ProductManager extends Component
{
    use WithFileUploads, WithPagination;

    public string $search = '';
    public string $categoryFilter = '';
    public string $statusFilter = '';

    public bool $showForm = false;
    public ?int $editingId = null;
    public ?string $message = null;
    public ?string $importResult = null;
    public array $importErrors = [];

    // Product fields
    public string $name = '';
    public ?string $sku = null;
    public ?string $barcode = null;
    public ?string $description = null;
    public ?int $category_id = null;
    public ?int $brand_id = null;
    public ?int $unit_id = null;
    public string $purchase_price = '0';
    public string $selling_price = '0';
    public string $wholesale_price = '0';
    public string $tax_percent = '0';
    public string $product_type = 'standard';
    public string $status = 'active';
    public string $min_stock = '0';
    public string $reorder_level = '0';
    public bool $is_perishable = false;
    public bool $weight_based = false;
    public bool $track_batch = false;
    public bool $track_serial = false;
    public ?int $warranty_months = null;
    public ?string $manufacturer = null;
    public ?string $generic_name = null;
    public ?string $strength = null;
    public ?string $dosage_form = null;
    public bool $requires_prescription = false;
    public string $classification = 'finished_goods';

    public array $variants = [];
    public array $removedVariantIds = [];
    public array $tiers = [];
    public array $bundleComponents = [];
    public $photo = null;
    public array $gallery = [];
    public $importFile = null;

    public array $behaviours = [];
    public bool $canImport = false;

    public function mount(): void
    {
        $tenant = $this->tenant();
        $slugs = array_merge([$tenant->industryProfile?->slug], $tenant->hybridIndustrySlugs());
        $profiles = IndustryProfile::whereIn('slug', array_filter($slugs))->where('is_active', true)->get();
        $behaviours = [];
        foreach ($profiles as $profile) {
            foreach ((array) ($profile->inventory_behaviour ?? []) as $b) {
                $behaviours[] = $b;
            }
        }
        $this->behaviours = array_values(array_unique($behaviours));
        $this->canImport = app(EntitlementService::class)->featureEnabled($tenant, 'products.import');
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function newProduct(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function editProduct(int $id): void
    {
        $tenant = $this->tenant();
        $product = Product::where('tenant_id', $tenant->id)
            ->with(['variants', 'priceTiers', 'bundleComponents'])->findOrFail($id);
        $this->resetForm();
        $this->editingId = $product->id;
        $this->name = $product->name;
        $this->sku = $product->sku;
        $this->barcode = $product->barcode;
        $this->description = $product->description;
        $this->category_id = $product->category_id;
        $this->brand_id = $product->brand_id;
        $this->unit_id = $product->unit_id;
        $this->purchase_price = (string) $product->purchase_price;
        $this->selling_price = (string) $product->selling_price;
        $this->wholesale_price = (string) $product->wholesale_price;
        $this->tax_percent = (string) $product->tax_percent;
        $this->product_type = $product->product_type;
        $this->status = $product->status;
        $this->min_stock = (string) $product->min_stock;
        $this->reorder_level = (string) $product->reorder_level;
        $this->is_perishable = $product->is_perishable;
        $this->weight_based = $product->weight_based;
        $this->track_batch = $product->track_batch;
        $this->track_serial = $product->track_serial;
        $this->warranty_months = $product->warranty_months;
        $this->manufacturer = $product->manufacturer;
        $this->generic_name = $product->generic_name;
        $this->strength = $product->strength;
        $this->dosage_form = $product->dosage_form;
        $this->requires_prescription = $product->requires_prescription;
        $this->classification = $product->attributes['classification'] ?? 'finished_goods';
        $this->variants = $product->variants->map(fn ($v) => [
            'id' => $v->id, 'name' => $v->name,
            'size' => $v->attributes['size'] ?? '', 'color' => $v->attributes['color'] ?? '', 'model' => $v->attributes['model'] ?? '',
            'sku' => $v->sku, 'barcode' => $v->barcode,
            'purchase_price' => (string) $v->purchase_price, 'selling_price' => (string) $v->selling_price,
            'wholesale_price' => (string) $v->wholesale_price, 'min_stock' => (string) $v->min_stock,
            'status' => $v->status,
        ])->all();
        $this->tiers = $product->priceTiers->map(fn ($t) => [
            'variant_id' => (int) $t->variant_id, 'min_quantity' => (string) $t->min_quantity, 'price' => (string) $t->price,
        ])->all();
        $this->bundleComponents = $product->bundleComponents->map(fn ($c) => [
            'component_product_id' => $c->component_product_id,
            'component_variant_id' => (int) $c->component_variant_id,
            'quantity' => (string) $c->quantity,
        ])->all();
        $this->showForm = true;
    }

    public function addVariantRow(): void
    {
        $this->variants[] = ['id' => null, 'name' => '', 'size' => '', 'color' => '', 'model' => '', 'sku' => null, 'barcode' => null, 'purchase_price' => '0', 'selling_price' => '0', 'wholesale_price' => '0', 'min_stock' => '0', 'status' => 'active'];
    }

    public function removeVariantRow(int $index): void
    {
        $row = $this->variants[$index] ?? null;
        if ($row && ! empty($row['id'])) {
            $this->removedVariantIds[] = (int) $row['id'];
        }
        unset($this->variants[$index]);
        $this->variants = array_values($this->variants);
    }

    public function addTierRow(): void
    {
        $this->tiers[] = ['variant_id' => 0, 'min_quantity' => '', 'price' => ''];
    }

    public function removeTierRow(int $index): void
    {
        unset($this->tiers[$index]);
        $this->tiers = array_values($this->tiers);
    }

    public function addBundleRow(): void
    {
        $this->bundleComponents[] = ['component_product_id' => null, 'component_variant_id' => 0, 'quantity' => '1'];
    }

    public function removeBundleRow(int $index): void
    {
        unset($this->bundleComponents[$index]);
        $this->bundleComponents = array_values($this->bundleComponents);
    }

    public function save(ProductService $service): void
    {
        $tenant = $this->tenant();
        $actor = auth()->user();
        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'wholesale_price' => ['required', 'numeric', 'min:0'],
            'tax_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'min_stock' => ['required', 'numeric', 'min:0'],
            'reorder_level' => ['required', 'numeric', 'min:0'],
            'photo' => ['nullable', 'image', 'max:2048'],
            'gallery.*' => ['nullable', 'image', 'max:2048'],
        ]);

        $data = [
            'name' => $this->name, 'sku' => $this->sku ?: null, 'barcode' => $this->barcode ?: null,
            'description' => $this->description, 'category_id' => $this->category_id,
            'brand_id' => $this->brand_id, 'unit_id' => $this->unit_id,
            'purchase_price' => $this->purchase_price, 'selling_price' => $this->selling_price,
            'wholesale_price' => $this->wholesale_price, 'tax_percent' => $this->tax_percent,
            'product_type' => $this->product_type, 'status' => $this->status,
            'min_stock' => $this->min_stock, 'reorder_level' => $this->reorder_level,
            'is_perishable' => $this->is_perishable, 'weight_based' => $this->weight_based,
            'track_batch' => $this->track_batch, 'track_serial' => $this->track_serial,
            'warranty_months' => $this->warranty_months, 'manufacturer' => $this->manufacturer,
            'generic_name' => $this->generic_name, 'strength' => $this->strength,
            'dosage_form' => $this->dosage_form, 'requires_prescription' => $this->requires_prescription,
            'attributes' => ['classification' => $this->classification],
            'price_tiers' => array_values(array_filter($this->tiers, fn ($t) => $t['min_quantity'] !== '' && $t['price'] !== '')),
            'bundle_components' => array_values(array_filter($this->bundleComponents, fn ($c) => ! empty($c['component_product_id']))),
        ];

        try {
            if ($this->editingId) {
                $product = Product::where('tenant_id', $tenant->id)->findOrFail($this->editingId);
                $product = $service->updateProduct($product, $actor, $data);
                $this->syncVariants($service, $tenant, $product);
                $this->message = 'Product updated.';
            } else {
                $product = $service->createProduct($tenant, $actor, $data);
                $this->syncVariants($service, $tenant, $product);
                $this->message = 'Product created.';
            }

            if ($this->photo) {
                $path = $service->storeImage($tenant, $product->id, $this->photo);
                if ($product->image_path) {
                    Storage::disk('local')->delete($product->image_path);
                }
                $product->update(['image_path' => $path]);
            }
            foreach ($this->gallery as $file) {
                $path = $service->storeImage($tenant, $product->id, $file);
                ProductImage::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'path' => $path, 'sort_order' => 0, 'is_primary' => false]);
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
            return;
        }

        $this->resetForm();
        $this->showForm = false;
    }

    private function syncVariants(ProductService $service, Tenant $tenant, Product $product): void
    {
        $actor = auth()->user();
        foreach ($this->removedVariantIds as $variantId) {
            $variant = $product->variants()->where('tenant_id', $tenant->id)->find($variantId);
            if ($variant) {
                $service->deleteVariant($variant, $actor);
            }
        }
        foreach ($this->variants as $row) {
            $attributes = array_filter([
                'size' => $row['size'] ?: null, 'color' => $row['color'] ?: null, 'model' => $row['model'] ?: null,
            ]);
            $name = $row['name'] ?: implode(' / ', array_values($attributes)) ?: 'Variant';
            $variantData = [
                'name' => $name, 'attributes' => $attributes ?: null,
                'sku' => $row['sku'] ?: null, 'barcode' => $row['barcode'] ?: null,
                'purchase_price' => $row['purchase_price'], 'selling_price' => $row['selling_price'],
                'wholesale_price' => $row['wholesale_price'], 'min_stock' => $row['min_stock'],
                'status' => $row['status'],
            ];
            if (! empty($row['id'])) {
                $variant = $product->variants()->where('tenant_id', $tenant->id)->findOrFail($row['id']);
                $service->updateVariant($variant, $actor, $variantData);
            } else {
                $service->createVariant($tenant, $product, $actor, $variantData);
            }
        }
    }

    public function deleteProduct(int $id, ProductService $service): void
    {
        $tenant = $this->tenant();
        $product = Product::where('tenant_id', $tenant->id)->findOrFail($id);
        try {
            $service->deleteProduct($product, auth()->user());
            $this->message = 'Product deleted.';
        } catch (ValidationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function archiveProduct(int $id, ProductService $service): void
    {
        $tenant = $this->tenant();
        $product = Product::where('tenant_id', $tenant->id)->findOrFail($id);
        $service->archiveProduct($product, auth()->user());
        $this->message = 'Product archived.';
    }

    public function importProducts(ProductImportExportService $service): void
    {
        $tenant = $this->tenant();
        if (! $this->canImport) {
            $this->addError('importFile', 'Product import is not included in your package.');
            return;
        }
        $this->validate(['importFile' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);
        $this->importErrors = [];
        try {
            $result = $service->importCsv($tenant, auth()->user(), file_get_contents($this->importFile->getRealPath()));
            $this->importResult = "Imported {$result['imported']} product(s).";
        } catch (ValidationException $e) {
            $messages = $e->errors()['file'] ?? [$e->getMessage()];
            $this->importErrors = is_array($messages) ? $messages : [$messages];
            // Flatten nested arrays (ValidationException wraps messages in arrays).
            $flat = [];
            array_walk_recursive($this->importErrors, function ($v) use (&$flat) { $flat[] = $v; });
            $this->importErrors = $flat;
        }
        $this->importFile = null;
    }

    public function resetForm(): void
    {
        $this->editingId = null;
        $this->name = '';
        $this->sku = null;
        $this->barcode = null;
        $this->description = null;
        $this->category_id = null;
        $this->brand_id = null;
        $this->unit_id = null;
        $this->purchase_price = '0';
        $this->selling_price = '0';
        $this->wholesale_price = '0';
        $this->tax_percent = '0';
        $this->product_type = 'standard';
        $this->status = 'active';
        $this->min_stock = '0';
        $this->reorder_level = '0';
        $this->is_perishable = false;
        $this->weight_based = false;
        $this->track_batch = false;
        $this->track_serial = false;
        $this->warranty_months = null;
        $this->manufacturer = null;
        $this->generic_name = null;
        $this->strength = null;
        $this->dosage_form = null;
        $this->requires_prescription = false;
        $this->classification = 'finished_goods';
        $this->variants = [];
        $this->removedVariantIds = [];
        $this->tiers = [];
        $this->bundleComponents = [];
        $this->photo = null;
        $this->gallery = [];
        $this->resetErrorBag();
    }

    public function render()
    {
        $tenant = $this->tenant();
        $products = Product::where('tenant_id', $tenant->id)
            ->with(['category', 'brandModel', 'unitModel', 'variants'])
            ->when($this->search, fn ($q) => $q->where(function ($qq) {
                $qq->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('sku', 'like', '%'.$this->search.'%')
                    ->orWhere('barcode', 'like', '%'.$this->search.'%');
            }))
            ->when($this->categoryFilter, fn ($q) => $q->where('category_id', $this->categoryFilter))
            ->when($this->statusFilter, fn ($q) => $q->where('status', $this->statusFilter))
            ->orderBy('name')->paginate(15);

        $allProducts = Product::where('tenant_id', $tenant->id)->with('variants')->orderBy('name')->get();
        $variantOptions = [];
        foreach ($allProducts as $p) {
            $variantOptions[$p->id] = $p->variants;
        }

        return view('livewire.tenant.product-manager', [
            'products' => $products,
            'categories' => Category::where('tenant_id', $tenant->id)->orderBy('name')->get(),
            'brands' => Brand::where('tenant_id', $tenant->id)->orderBy('name')->get(),
            'units' => Unit::where('tenant_id', $tenant->id)->orderBy('name')->get(),
            'allProducts' => $allProducts,
            'variantOptions' => $variantOptions,
            'productCount' => Product::where('tenant_id', $tenant->id)->count(),
            'productLimit' => app(EntitlementService::class)->limit($tenant, 'products'),
        ]);
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');

        return $tenant;
    }
}
