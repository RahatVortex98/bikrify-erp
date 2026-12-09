<?php

namespace App\Livewire\Tenant;

use App\Models\Batch;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\PurchaseService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class PurchaseManager extends Component
{
    use WithPagination;

    public string $search = '';
    public string $statusFilter = '';
    public string $supplierFilter = '';

    public ?int $selectedId = null;
    public bool $showForm = false;
    public ?int $editingId = null;
    public ?string $message = null;

    // PO form
    public ?int $supplier_id = null;
    public ?int $branch_id = null;
    public ?int $warehouse_id = null;
    public ?string $reference = null;
    public string $order_date = '';
    public ?string $expected_date = null;
    public ?string $notes = null;
    public array $lines = [];
    public string $formKey;

    // Receive / return / payment panels
    public array $receiveLines = [];
    public array $returnLines = [];
    public ?string $returnReason = null;
    public string $receiveKey;
    public string $returnKey;
    public string $payKey;
    public string $payAmount = '';
    public string $payMethod = 'cash';
    public ?string $payReference = null;
    public string $payDate = '';
    public ?string $payNotes = null;

    public function mount(): void
    {
        $this->formKey = (string) Str::uuid();
        $this->receiveKey = (string) Str::uuid();
        $this->returnKey = (string) Str::uuid();
        $this->payKey = (string) Str::uuid();
        $this->order_date = now()->toDateString();
        $this->payDate = now()->toDateString();
        $this->addLine();
    }

    public function addLine(): void
    {
        $this->lines[] = ['product_id' => null, 'variant_id' => 0, 'quantity' => '1', 'unit_cost' => '0', 'discount_amount' => '0', 'tax_percent' => '0'];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function updatedLines($value, string $key): void
    {
        [$index, $field] = explode('.', $key) + [null, null];
        if ($field === 'product_id' && $value) {
            $product = Product::where('tenant_id', $this->tenant()->id)->find($value);
            if ($product) {
                $this->lines[$index]['variant_id'] = 0;
                $this->lines[$index]['unit_cost'] = (string) $product->purchase_price;
            }
        }
    }

    public function updatedBranchId(): void
    {
        $this->warehouse_id = null;
    }

    public function newPurchase(): void
    {
        $this->resetFormState();
        $this->showForm = true;
    }

    public function editPurchase(int $id, PurchaseService $service): void
    {
        $purchase = $service->resolvePurchase($this->tenant(), $id);
        if (! $purchase->isEditable()) {
            $this->addError('purchase', 'Only draft purchase orders can be edited.');

            return;
        }
        $this->editingId = $purchase->id;
        $this->supplier_id = $purchase->supplier_id;
        $this->branch_id = $purchase->branch_id;
        $this->warehouse_id = $purchase->warehouse_id;
        $this->reference = $purchase->reference;
        $this->order_date = $purchase->order_date->toDateString();
        $this->expected_date = $purchase->expected_date?->toDateString();
        $this->notes = $purchase->notes;
        $this->lines = $purchase->items->map(fn ($i) => [
            'product_id' => $i->product_id, 'variant_id' => (int) $i->variant_id,
            'quantity' => (string) $i->quantity, 'unit_cost' => (string) $i->unit_cost,
            'discount_amount' => (string) $i->discount_amount, 'tax_percent' => (string) $i->tax_percent,
        ])->all();
        $this->showForm = true;
    }

    public function savePurchase(PurchaseService $service): void
    {
        $tenant = $this->tenant();
        $this->validate([
            'supplier_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer'],
            'warehouse_id' => ['required', 'integer'],
            'order_date' => ['required', 'date'],
        ]);

        $lines = array_values(array_filter($this->lines, fn ($l) => ! empty($l['product_id'])));
        $data = [
            'supplier_id' => $this->supplier_id, 'branch_id' => $this->branch_id,
            'warehouse_id' => $this->warehouse_id, 'reference' => $this->reference,
            'order_date' => $this->order_date, 'expected_date' => $this->expected_date ?: null,
            'notes' => $this->notes, 'lines' => $lines,
        ];

        try {
            if ($this->editingId) {
                $purchase = $service->resolvePurchase($tenant, $this->editingId);
                $service->updatePurchase($purchase, auth()->user(), $data);
                $this->message = 'Purchase order updated.';
            } else {
                $data['idempotency_key'] = $this->formKey;
                $purchase = $service->createPurchase($tenant, auth()->user(), $data);
                $this->message = 'Purchase order '.$purchase->reference.' created as draft.';
            }
        } catch (ValidationException|AuthorizationException $e) {
            $this->surface($e);

            return;
        }

        $this->formKey = (string) Str::uuid();
        $this->resetFormState();
        $this->selectedId = $purchase->id ?? $this->selectedId;
        $this->buildPanels($service);
    }

    public function selectPurchase(int $id, PurchaseService $service): void
    {
        $this->selectedId = $this->selectedId === $id ? null : $id;
        $this->showForm = false;
        if ($this->selectedId) {
            $this->buildPanels($service);
        }
    }

    public function placeOrder(int $id, PurchaseService $service): void
    {
        try {
            $purchase = $service->resolvePurchase($this->tenant(), $id);
            $service->orderPurchase($purchase, auth()->user());
            $this->message = 'Purchase order placed.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->surface($e);
        }
    }

    public function cancelOrder(int $id, PurchaseService $service): void
    {
        try {
            $purchase = $service->resolvePurchase($this->tenant(), $id);
            $service->cancelPurchase($purchase, auth()->user());
            $this->message = 'Purchase order cancelled.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->surface($e);
        }
    }

    public function deleteOrder(int $id, PurchaseService $service): void
    {
        try {
            $purchase = $service->resolvePurchase($this->tenant(), $id);
            $service->deletePurchase($purchase, auth()->user());
            $this->message = 'Draft purchase order deleted.';
            if ($this->selectedId === $id) {
                $this->selectedId = null;
            }
        } catch (ValidationException|AuthorizationException $e) {
            $this->surface($e);
        }
    }

    public function submitReceive(PurchaseService $service): void
    {
        $tenant = $this->tenant();
        $purchase = $service->resolvePurchase($tenant, $this->selectedId);
        $lines = [];
        foreach ($this->receiveLines as $itemId => $row) {
            if ((float) ($row['quantity'] ?? 0) <= 0) {
                continue;
            }
            $lines[] = [
                'purchase_item_id' => (int) $itemId, 'quantity' => $row['quantity'],
                'batch_id' => (int) ($row['batch_id'] ?? 0), 'batch_number' => $row['batch_number'] ?: null,
                'manufacture_date' => $row['manufacture_date'] ?: null, 'expiry_date' => $row['expiry_date'] ?: null,
                'serials' => array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $row['serials'] ?? '') ?: []))),
            ];
        }

        try {
            $receipt = $service->receivePurchase($purchase, auth()->user(), [
                'lines' => $lines, 'idempotency_key' => $this->receiveKey,
            ]);
            $this->message = 'Goods received ('.$receipt->receipt_no.'). Stock updated.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->surface($e);

            return;
        }

        $this->receiveKey = (string) Str::uuid();
        $this->buildPanels($service);
    }

    public function submitReturn(PurchaseService $service): void
    {
        $tenant = $this->tenant();
        $purchase = $service->resolvePurchase($tenant, $this->selectedId);
        $lines = [];
        foreach ($this->returnLines as $itemId => $row) {
            if ((float) ($row['quantity'] ?? 0) <= 0) {
                continue;
            }
            $lines[] = [
                'purchase_item_id' => (int) $itemId, 'quantity' => $row['quantity'],
                'batch_id' => (int) ($row['batch_id'] ?? 0),
                'serials' => array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $row['serials'] ?? '') ?: []))),
            ];
        }

        try {
            $return = $service->returnPurchase($purchase, auth()->user(), [
                'lines' => $lines, 'reason' => $this->returnReason, 'idempotency_key' => $this->returnKey,
            ]);
            $this->message = 'Return '.$return->return_no.' posted. Stock reduced by ৳'.number_format((float) $return->total_value, 2).'.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->surface($e);

            return;
        }

        $this->returnKey = (string) Str::uuid();
        $this->returnReason = null;
        $this->buildPanels($service);
    }

    public function submitPayment(PurchaseService $service): void
    {
        $tenant = $this->tenant();
        $purchase = $service->resolvePurchase($tenant, $this->selectedId);
        $this->validate([
            'payAmount' => ['required', 'numeric', 'gt:0'],
            'payMethod' => ['required', 'string'],
            'payDate' => ['required', 'date'],
        ]);

        try {
            $service->recordPayment($purchase, auth()->user(), [
                'amount' => $this->payAmount, 'payment_method' => $this->payMethod,
                'reference' => $this->payReference, 'paid_at' => $this->payDate,
                'notes' => $this->payNotes, 'idempotency_key' => $this->payKey,
            ]);
            $this->message = 'Payment recorded.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->surface($e);

            return;
        }

        $this->payKey = (string) Str::uuid();
        $this->payAmount = '';
        $this->payReference = null;
        $this->payNotes = null;
    }

    public function render(PurchaseService $service)
    {
        $tenant = $this->tenant();
        $actor = auth()->user();
        $purchases = $service->purchasesQuery($tenant, $actor, [
            'search' => $this->search, 'status' => $this->statusFilter, 'supplier_id' => $this->supplierFilter ?: null,
        ])->paginate(15);

        $selected = null;
        $batches = collect();
        if ($this->selectedId) {
            $selected = $service->resolvePurchase($tenant, $this->selectedId);
            $selected->load(['items.product', 'items.variant', 'receipts.items.batch', 'returns.items.batch', 'payments', 'supplier']);
            $productIds = $selected->items->pluck('product_id')->unique();
            $batches = Batch::where('tenant_id', $tenant->id)->whereIn('product_id', $productIds)->orderBy('batch_number')->get()->groupBy('product_id');
        }

        return view('livewire.tenant.purchase-manager', [
            'purchases' => $purchases,
            'selected' => $selected,
            'batches' => $batches,
            'suppliers' => Supplier::where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('name')->get(),
            'products' => Product::where('tenant_id', $tenant->id)->where('status', 'active')->with('variants')->orderBy('name')->get(),
            'branches' => BranchAccess::accessibleBranches($actor)->orderBy('name')->get(),
            'warehouses' => $this->branch_id ? BranchAccess::accessibleWarehouses($actor)->where('branch_id', $this->branch_id)->orderBy('name')->get() : collect(),
        ]);
    }

    private function buildPanels(PurchaseService $service): void
    {
        if (! $this->selectedId) {
            return;
        }
        $purchase = $service->resolvePurchase($this->tenant(), $this->selectedId);
        $purchase->load('items');
        $this->receiveLines = [];
        $this->returnLines = [];
        foreach ($purchase->items as $item) {
            $this->receiveLines[$item->id] = ['quantity' => '', 'batch_id' => 0, 'batch_number' => null, 'manufacture_date' => null, 'expiry_date' => null, 'serials' => ''];
            $this->returnLines[$item->id] = ['quantity' => '', 'batch_id' => 0, 'serials' => ''];
        }
    }

    private function resetFormState(): void
    {
        $this->reset(['editingId', 'supplier_id', 'branch_id', 'warehouse_id', 'reference', 'expected_date', 'notes']);
        $this->order_date = now()->toDateString();
        $this->lines = [];
        $this->addLine();
        $this->showForm = false;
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
            $this->addError('purchase', $e->getMessage());
        }
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');

        return $tenant;
    }
}
