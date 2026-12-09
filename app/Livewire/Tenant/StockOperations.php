<?php

namespace App\Livewire\Tenant;

use App\Models\Batch;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\InventoryService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class StockOperations extends Component
{
    public string $operation = 'in'; // in | out | opening
    public string $movementKind = 'purchase_in'; // purchase_in | return_in | sale_out | damage_out
    public ?int $branch_id = null;
    public ?int $warehouse_id = null;
    public ?int $product_id = null;
    public int $variant_id = 0;
    public int $batch_id = 0;
    public ?string $batch_number = null;
    public ?string $expiry_date = null;
    public ?string $manufacture_date = null;
    public string $quantity = '';
    public string $unit_cost = '';
    public ?string $reason = null;
    public string $serialsText = '';
    public ?string $message = null;
    public string $operationKey;

    public function mount(): void
    {
        $this->operationKey = (string) Str::uuid();
    }

    public function updatedOperation(): void
    {
        $this->movementKind = match ($this->operation) {
            'in' => 'purchase_in',
            'out' => 'sale_out',
            default => 'purchase_in',
        };
    }

    public function updatedProductId(): void
    {
        $this->variant_id = 0;
        $this->batch_id = 0;
        $this->batch_number = null;
        $this->serialsText = '';
        $product = $this->selectedProduct();
        if ($product) {
            $this->unit_cost = (string) $product->purchase_price;
        }
    }

    public function updatedBranchId(): void
    {
        $this->warehouse_id = null;
    }

    public function submit(InventoryService $inventory): void
    {
        $tenant = $this->tenant();
        $actor = auth()->user();
        $this->validate([
            'branch_id' => ['required', 'integer'],
            'warehouse_id' => ['required', 'integer'],
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        $product = $this->selectedProduct();
        $serials = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $this->serialsText) ?: [])));

        $line = [
            'product_id' => $this->product_id,
            'variant_id' => $this->variant_id,
            'batch_id' => $this->batch_id,
            'batch_number' => $this->batch_number,
            'expiry_date' => $this->expiry_date ?: null,
            'manufacture_date' => $this->manufacture_date ?: null,
            'quantity' => $this->quantity,
            'unit_cost' => $this->unit_cost !== '' ? $this->unit_cost : null,
            'serials' => $serials,
            'reason' => $this->reason,
        ];
        $payload = [
            'branch_id' => $this->branch_id, 'warehouse_id' => $this->warehouse_id,
            'lines' => [$line], 'idempotency_key' => $this->operationKey,
        ];

        try {
            if ($this->operation === 'opening') {
                $inventory->openingStock($tenant, $actor, $payload);
                $this->message = 'Opening stock recorded.';
            } elseif ($this->operation === 'out') {
                $payload['movement_type'] = $this->movementKind;
                $inventory->stockOut($tenant, $actor, $payload);
                $this->message = 'Stock out recorded.';
            } else {
                $payload['movement_type'] = $this->movementKind;
                $inventory->stockIn($tenant, $actor, $payload);
                $this->message = 'Stock in recorded.';
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
            return;
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            $this->addError('branch_id', $e->getMessage());
            return;
        }

        // Fresh key so a refresh/re-submit cannot duplicate this operation.
        $this->operationKey = (string) Str::uuid();
        $this->quantity = '';
        $this->serialsText = '';
        $this->batch_number = null;
        $this->reason = null;
    }

    public function render(InventoryService $inventory)
    {
        $tenant = $this->tenant();
        $product = $this->selectedProduct();
        $variants = $product ? $product->variants()->orderBy('name')->get() : collect();
        $batches = $product && $product->track_batch
            ? Batch::where('tenant_id', $tenant->id)->where('product_id', $product->id)->where('variant_id', $this->variant_id)->orderBy('expiry_date')->get()
            : collect();

        $available = null;
        $fefoPreview = null;
        $fefoError = null;
        if ($product && $this->branch_id && $this->warehouse_id) {
            $available = $inventory->availableQuantity($tenant, $this->branch_id, $this->warehouse_id, $product->id, $this->variant_id, $this->batch_id);
            if ($this->operation === 'out' && $product->track_batch && $this->batch_id === 0 && empty($this->batch_number) && is_numeric($this->quantity) && (float) $this->quantity > 0) {
                try {
                    $fefoPreview = $inventory->fefoAllocations($tenant, $this->branch_id, $this->warehouse_id, $product, $this->variant_id, (float) $this->quantity);
                } catch (ValidationException $e) {
                    $fefoError = $e->getMessage();
                }
            }
        }

        return view('livewire.tenant.stock-operations', [
            'products' => Product::where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('name')->get(),
            'variants' => $variants,
            'batches' => $batches,
            'product' => $product,
            'branches' => BranchAccess::accessibleBranches(auth()->user())->orderBy('name')->get(),
            'warehouses' => $this->branch_id
                ? BranchAccess::accessibleWarehouses(auth()->user())->where('branch_id', $this->branch_id)->orderBy('name')->get()
                : collect(),
            'available' => $available,
            'fefoPreview' => $fefoPreview,
            'fefoError' => $fefoError,
        ]);
    }

    private function selectedProduct(): ?Product
    {
        if (! $this->product_id) {
            return null;
        }
        $tenant = $this->tenant();

        return Product::where('tenant_id', $tenant->id)->find($this->product_id);
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');

        return $tenant;
    }
}
