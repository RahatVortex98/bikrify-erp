<?php

namespace App\Livewire\Tenant;

use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\Tenant;
use App\Models\Unit;
use App\Services\BranchAccess;
use App\Services\InventoryService;
use App\Services\SaleService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class PosTerminal extends Component
{
    public int $branch_id = 0;
    public int $warehouse_id = 0;
    public ?int $customer_id = null;
    public string $customerSearch = '';
    public array $customerResults = [];

    public string $search = '';
    public array $results = [];
    public array $lines = [];
    public array $payments = [['method' => 'cash', 'amount' => '']];
    public string $invoiceDiscount = '0';
    public string $notes = '';
    public ?int $heldSaleId = null;
    public array $heldSales = [];
    public ?int $receiptSaleId = null;
    public ?string $message = null;
    public ?string $notice = null;
    public string $checkoutKey = '';
    public bool $prescriptionRequired = false;
    public bool $negativeStockAllowed = false;

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function mount(SaleService $sales): void
    {
        $tenant = $this->tenant();
        if (auth()->user()?->isPlatformAdmin()) {
            abort(403);
        }
        $branch = BranchAccess::accessibleBranches(auth()->user())->orderBy('id')->first();
        $this->branch_id = $branch?->id ?? 0;
        $warehouse = BranchAccess::accessibleWarehouses(auth()->user())->where('branch_id', $this->branch_id)->orderBy('id')->first();
        $this->warehouse_id = $warehouse?->id ?? 0;
        $this->checkoutKey = (string) Str::uuid();
        $this->prescriptionRequired = $sales->prescriptionRecordingRequired($tenant);
        $this->negativeStockAllowed = $sales->allowsNegativeStock($tenant);
        $this->loadHeldSales();
    }

    public function loadHeldSales(): void
    {
        $this->heldSales = Sale::where('tenant_id', $this->tenant()->id)->where('status', Sale::HELD)
            ->with('customer')->orderByDesc('id')->limit(10)->get()
            ->map(fn (Sale $s) => ['id' => $s->id, 'invoice_no' => $s->invoice_no, 'customer' => $s->customer?->name ?? 'Walk-in', 'total' => (float) $s->grand_total, 'created' => $s->created_at->format('H:i')])
            ->all();
    }

    public function branches()
    {
        return BranchAccess::accessibleBranches(auth()->user())->orderBy('name')->get();
    }

    public function warehouses()
    {
        return BranchAccess::accessibleWarehouses(auth()->user())->where('branch_id', $this->branch_id)->orderBy('name')->get();
    }

    public function updatedBranchId(): void
    {
        $warehouse = BranchAccess::accessibleWarehouses(auth()->user())->where('branch_id', $this->branch_id)->orderBy('id')->first();
        $this->warehouse_id = $warehouse?->id ?? 0;
        $this->results = [];
        foreach ($this->lines as $key => $line) {
            $this->refreshLineStock($key);
        }
    }

    public function updatedCustomerSearch(): void
    {
        $term = trim($this->customerSearch);
        $this->customerResults = $term === '' ? [] : Customer::where('tenant_id', $this->tenant()->id)
            ->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%");
            })->where('status', 'active')->orderBy('name')->limit(8)->get()
            ->map(fn (Customer $c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'code' => $c->code])->all();
    }

    public function selectCustomer(int $id): void
    {
        $this->customer_id = $id;
        $this->customerSearch = '';
        $this->customerResults = [];
    }

    public function clearCustomer(): void
    {
        $this->customer_id = null;
    }

    public function updatedSearch(): void
    {
        $term = trim($this->search);
        if (strlen($term) < 2) {
            $this->results = [];
            return;
        }
        $products = Product::where('tenant_id', $this->tenant()->id)->where('status', 'active')
            ->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%")->orWhere('barcode', 'like', "%{$term}%");
            })->with(['variants', 'images'])->orderBy('name')->limit(12)->get();
        $availability = $this->availabilityMap($products->pluck('id')->all());
        $this->results = $products->map(function (Product $p) use ($availability) {
            return [
                'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'barcode' => $p->barcode,
                'price' => (float) $p->selling_price, 'unit' => $p->unitName(),
                'track_batch' => (bool) $p->track_batch, 'track_serial' => (bool) $p->track_serial,
                'requires_prescription' => (bool) $p->requires_prescription,
                'image_url' => $p->image_path ? route('app.products.image', $p->id) : null,
                'available' => $availability[$p->id.':0'] ?? 0.0,
                'variants' => $p->variants->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'price' => (float) $v->selling_price, 'available' => $availability[$p->id.':'.$v->id] ?? 0.0])->all(),
            ];
        })->all();
    }

    /** Barcode scanners send the code + Enter: an exact match adds the item at once. */
    public function scanBarcode(): void
    {
        $term = trim($this->search);
        if ($term === '') {
            return;
        }
        $product = Product::where('tenant_id', $this->tenant()->id)->where('status', 'active')
            ->where(function ($q) use ($term): void {
                $q->where('barcode', $term)->orWhere('sku', $term);
            })->first();
        if ($product) {
            $this->addProduct($product->id);
            $this->search = '';
            $this->results = [];
            $this->notice = 'Added '.$product->name.' ('.$product->sku.')';
        } else {
            $this->updatedSearch();
        }
    }

    private function availabilityMap(array $productIds): array
    {
        if ($productIds === [] || $this->branch_id === 0) {
            return [];
        }
        $rows = StockBalance::where('tenant_id', $this->tenant()->id)
            ->where('branch_id', $this->branch_id)->where('warehouse_id', $this->warehouse_id)
            ->whereIn('product_id', $productIds)
            ->selectRaw('product_id, variant_id, sum(quantity - reserved_quantity) as available')
            ->groupBy('product_id', 'variant_id')->get();
        $map = [];
        foreach ($rows as $row) {
            $map[$row->product_id.':'.(int) $row->variant_id] = round((float) $row->available, 4);
        }

        return $map;
    }

    public function addProduct(int $productId, int $variantId = 0): void
    {
        $product = Product::where('tenant_id', $this->tenant()->id)->with(['variants', 'images'])->findOrFail($productId);
        foreach ($this->lines as $key => $line) {
            if ($line['product_id'] === $productId && (int) $line['variant_id'] === $variantId && (int) $line['unit_id'] === (int) ($product->unit_id ?? 0)) {
                $this->lines[$key]['quantity'] = (string) ((float) $this->lines[$key]['quantity'] + 1);
                $this->refreshLineStock($key);
                return;
            }
        }
        $units = $this->unitsFor($product);
        $availability = $this->availabilityMap([$productId]);
        $this->lines[] = [
            'key' => Str::uuid()->toString(), 'product_id' => $product->id, 'variant_id' => $variantId,
            'name' => $product->name, 'sku' => $product->sku,
            'image_url' => $product->image_path ? route('app.products.image', $product->id) : null,
            'track_batch' => (bool) $product->track_batch, 'track_serial' => (bool) $product->track_serial,
            'requires_prescription' => (bool) $product->requires_prescription,
            'is_perishable' => (bool) $product->is_perishable, 'weight_based' => (bool) $product->weight_based,
            'variants' => $product->variants->map(fn ($v) => ['id' => $v->id, 'name' => $v->name])->all(),
            'units' => $units, 'unit_id' => (int) ($product->unit_id ?? 0),
            'quantity' => '1', 'discount' => '0', 'tax' => (string) ($product->tax_percent ?? 0),
            'batch_id' => 0, 'batches' => $this->batchesFor($product, $variantId),
            'serials' => '', 'prescription_ref' => '',
            'available' => $availability[$productId.':'.$variantId] ?? 0.0,
        ];
    }

    private function unitsFor(Product $product): array
    {
        $units = Unit::where('tenant_id', $this->tenant()->id)->where('is_active', true)
            ->where(function ($q) use ($product): void {
                $q->where('id', $product->unit_id)->orWhere('base_unit_id', $product->unit_id);
            })->orderBy('name')->get();

        return $units->map(fn (Unit $u) => [
            'id' => $u->id, 'name' => $u->name,
            'factor' => (int) $u->id === (int) $product->unit_id ? 1.0 : (float) $u->conversion_factor,
        ])->all();
    }

    private function batchesFor(Product $product, int $variantId): array
    {
        if (! $product->track_batch) {
            return [];
        }
        $balances = StockBalance::where('tenant_id', $this->tenant()->id)
            ->where('branch_id', $this->branch_id)->where('warehouse_id', $this->warehouse_id)
            ->where('product_id', $product->id)->where('variant_id', $variantId)->where('batch_id', '>', 0)
            ->whereRaw('quantity - reserved_quantity > 0')->pluck('batch_id')->all();
        if ($balances === []) {
            return [];
        }

        return Batch::whereIn('id', $balances)->whereDate('expiry_date', '>=', now()->toDateString())
            ->orWhereNull('expiry_date')->orderBy('expiry_date')->get()
            ->map(fn (Batch $b) => ['id' => $b->id, 'number' => $b->batch_number, 'expiry' => $b->expiry_date?->toDateString()])->all();
    }

    private function refreshLineStock(string $key): void
    {
        foreach ($this->lines as $i => $line) {
            if ($line['key'] === $key) {
                $availability = $this->availabilityMap([$line['product_id']]);
                $this->lines[$i]['available'] = $availability[$line['product_id'].':'.(int) $line['variant_id']] ?? 0.0;
                $product = Product::find($line['product_id']);
                if ($product) {
                    $this->lines[$i]['batches'] = $this->batchesFor($product, (int) $line['variant_id']);
                }
            }
        }
    }

    public function removeLine(string $key): void
    {
        $this->lines = array_values(array_filter($this->lines, fn ($l) => $l['key'] !== $key));
    }

    public function changeVariant(string $key, int $variantId): void
    {
        foreach ($this->lines as $i => $line) {
            if ($line['key'] === $key) {
                $this->lines[$i]['variant_id'] = $variantId;
                $this->lines[$i]['batch_id'] = 0;
                $this->refreshLineStock($key);
            }
        }
    }

    public function addPaymentRow(): void
    {
        $this->payments[] = ['method' => 'card', 'amount' => ''];
    }

    public function removePaymentRow(int $index): void
    {
        unset($this->payments[$index]);
        $this->payments = array_values($this->payments);
    }

    private function payloadLines(): array
    {
        $lines = [];
        foreach ($this->lines as $line) {
            $lines[] = [
                'product_id' => $line['product_id'], 'variant_id' => (int) $line['variant_id'],
                'unit_id' => (int) $line['unit_id'], 'quantity' => (float) $line['quantity'],
                'discount_amount' => (float) $line['discount'], 'tax_percent' => (float) $line['tax'],
                'batch_id' => (int) $line['batch_id'],
                'serials' => array_values(array_filter(array_map('trim', explode(',', (string) $line['serials'])))),
                'prescription_ref' => trim((string) $line['prescription_ref']) ?: null,
            ];
        }

        return $lines;
    }

    private function payloadPayments(): array
    {
        $payments = [];
        foreach ($this->payments as $payment) {
            if ((float) ($payment['amount'] ?? 0) > 0) {
                $payments[] = ['payment_method' => $payment['method'], 'amount' => (float) $payment['amount']];
            }
        }

        return $payments;
    }

    private function payload(): array
    {
        return [
            'branch_id' => $this->branch_id, 'warehouse_id' => $this->warehouse_id,
            'customer_id' => $this->customer_id, 'lines' => $this->payloadLines(),
            'invoice_discount' => (float) $this->invoiceDiscount,
            'payments' => $this->payloadPayments(), 'notes' => $this->notes ?: null,
            'idempotency_key' => $this->checkoutKey,
        ];
    }

    public function holdCart(SaleService $sales): void
    {
        try {
            $sale = $sales->createDraftSale($this->tenant(), auth()->user(), $this->payload(), Sale::HELD);
            $this->message = 'Cart held as '.$sale->invoice_no.'. Stock is reserved for 2 hours.';
            $this->resetCart();
            $this->loadHeldSales();
        } catch (\Throwable $e) {
            $this->surface($e);
        }
    }

    public function saveDraft(SaleService $sales): void
    {
        try {
            $sale = $sales->createDraftSale($this->tenant(), auth()->user(), $this->payload(), Sale::DRAFT);
            $this->message = 'Draft saved as '.$sale->invoice_no.'.';
            $this->resetCart();
        } catch (\Throwable $e) {
            $this->surface($e);
        }
    }

    public function checkout(SaleService $sales): void
    {
        try {
            if ($this->heldSaleId) {
                $sale = $sales->resolveSale($this->tenant(), $this->heldSaleId);
                $sales->updateDraftSale($sale, auth()->user(), $this->payload());
                $sale = $sales->completeSale($sale->fresh(), auth()->user(), $this->payload());
            } else {
                $sale = $sales->checkout($this->tenant(), auth()->user(), $this->payload());
            }
            $this->receiptSaleId = $sale->id;
            $this->message = 'Sale completed: '.$sale->invoice_no.' — ৳'.number_format((float) $sale->grand_total, 2)
                .($sale->dueAmount() > 0 ? ' (due ৳'.number_format($sale->dueAmount(), 2).')' : ' (paid in full)');
            $this->checkoutKey = (string) Str::uuid();
            $this->resetCart();
            $this->loadHeldSales();
        } catch (\Throwable $e) {
            $this->surface($e);
        }
    }

    public function resumeHeld(int $id, SaleService $sales, InventoryService $inventory): void
    {
        $sale = $sales->resolveSale($this->tenant(), $id);
        if ($sale->status !== Sale::HELD) {
            $this->addError('cart', 'That cart is no longer held.');
            return;
        }
        $this->heldSaleId = $sale->id;
        $this->branch_id = $sale->branch_id;
        $this->warehouse_id = $sale->warehouse_id;
        $this->customer_id = $sale->customer_id;
        $this->notes = $sale->notes ?? '';
        $this->invoiceDiscount = (string) max(0, (float) $sale->discount_total - $sale->items->sum(fn ($i) => (float) $i->discount_amount));
        $this->lines = [];
        foreach ($sale->items()->with('product')->get() as $item) {
            $product = $item->product;
            $units = $this->unitsFor($product);
            // Recover the unit the cashier chose from the stored factor.
            $unitId = (int) ($product->unit_id ?? 0);
            foreach ($units as $unit) {
                if (abs($unit['factor'] - (float) $item->unit_factor) < 0.0001) {
                    $unitId = $unit['id'];
                    break;
                }
            }
            $this->lines[] = [
                'key' => Str::uuid()->toString(), 'product_id' => $item->product_id, 'variant_id' => (int) $item->variant_id,
                'name' => $product->name, 'sku' => $product->sku,
                'image_url' => $product->image_path ? route('app.products.image', $product->id) : null,
                'track_batch' => (bool) $product->track_batch, 'track_serial' => (bool) $product->track_serial,
                'requires_prescription' => (bool) $product->requires_prescription,
                'is_perishable' => (bool) $product->is_perishable, 'weight_based' => (bool) $product->weight_based,
                'variants' => $product->variants->map(fn ($v) => ['id' => $v->id, 'name' => $v->name])->all(),
                'units' => $units, 'unit_id' => $unitId,
                'quantity' => (string) $item->quantity, 'discount' => (string) $item->discount_amount,
                'tax' => (string) $item->tax_percent, 'batch_id' => 0,
                'batches' => $this->batchesFor($product, (int) $item->variant_id),
                'serials' => implode(', ', $item->serial_numbers ?? []), 'prescription_ref' => $item->prescription_ref ?? '',
                'available' => ($this->availabilityMap([$item->product_id])[$item->product_id.':'.(int) $item->variant_id] ?? 0.0),
            ];
        }
        $this->message = 'Resumed held cart '.$sale->invoice_no.'.';
    }

    public function discardHeld(int $id, SaleService $sales): void
    {
        try {
            $sale = $sales->resolveSale($this->tenant(), $id);
            $sales->cancelDraftSale($sale, auth()->user());
            $this->message = 'Held cart discarded and its reservations released.';
            if ($this->heldSaleId === $id) {
                $this->resetCart();
            }
            $this->loadHeldSales();
        } catch (\Throwable $e) {
            $this->surface($e);
        }
    }

    public function newSale(): void
    {
        $this->resetCart();
    }

    private function resetCart(): void
    {
        $this->lines = [];
        $this->payments = [['method' => 'cash', 'amount' => '']];
        $this->invoiceDiscount = '0';
        $this->notes = '';
        $this->customer_id = null;
        $this->heldSaleId = null;
        $this->search = '';
        $this->results = [];
        $this->resetErrorBag();
    }

    private function surface(\Throwable $e): void
    {
        if ($e instanceof ValidationException) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
        } elseif ($e instanceof AuthorizationException && str_contains($e->getMessage(), 'branch')) {
            $this->addError('branch_id', $e->getMessage());
        } else {
            $this->addError('sale', $e->getMessage());
        }
    }

    public function render(SaleService $sales)
    {
        $totals = ['subtotal' => 0.0, 'discount_total' => 0.0, 'tax_total' => 0.0, 'grand_total' => 0.0];
        $previewError = null;
        if ($this->lines !== []) {
            try {
                $customer = $this->customer_id ? Customer::where('tenant_id', $this->tenant()->id)->find($this->customer_id) : null;
                $resolved = $sales->calculateLines($this->tenant(), $customer, $this->payloadLines());
                $totals = $sales->computeTotals($resolved, (float) $this->invoiceDiscount);
            } catch (ValidationException $e) {
                $previewError = collect($e->errors())->flatten()->first();
            }
        }
        $receipt = $this->receiptSaleId ? Sale::where('tenant_id', $this->tenant()->id)->with(['items.product', 'payments', 'customer', 'branch'])->find($this->receiptSaleId) : null;
        $receiptSettings = $sales->receiptSettings($this->tenant());

        return view('livewire.tenant.pos-terminal', [
            'totals' => $totals, 'previewError' => $previewError, 'receipt' => $receipt,
            'receiptSettings' => $receiptSettings,
            'customerName' => $this->customer_id ? Customer::where('tenant_id', $this->tenant()->id)->find($this->customer_id)?->name : null,
            'canManage' => auth()->user()?->canManageTenant() ?? false,
        ]);
    }
}
