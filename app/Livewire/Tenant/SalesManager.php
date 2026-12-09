<?php

namespace App\Livewire\Tenant;

use App\Models\Batch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\SaleService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class SalesManager extends Component
{
    use WithPagination;

    public string $search = '';
    public string $statusFilter = '';
    public string $branchFilter = '';
    public string $from = '';
    public string $to = '';
    public ?int $selectedId = null;
    public ?string $message = null;

    // Payment form
    public string $payAmount = '';
    public string $payMethod = 'cash';
    public ?string $payReference = null;

    // Cancel form
    public string $cancelReason = '';
    public bool $showCancel = false;

    // Return form
    public bool $showReturn = false;
    public array $returnLines = [];
    public string $returnReason = '';
    public string $refundMethod = 'none';
    public bool $isExchange = false;
    public string $exchangeSearch = '';
    public array $exchangeResults = [];
    public array $exchangeLines = [];

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    private function filters(): array
    {
        return array_filter([
            'status' => $this->statusFilter, 'branch_id' => $this->branchFilter,
            'from' => $this->from, 'to' => $this->to, 'search' => $this->search,
        ]);
    }

    public function selectSale(int $id): void
    {
        $this->selectedId = $id;
        $this->reset(['showReturn', 'showCancel', 'returnLines', 'exchangeLines', 'isExchange', 'payAmount']);
        $this->refundMethod = 'none';
        $this->initReturnLines();
    }

    public function clearSelection(): void
    {
        $this->selectedId = null;
        $this->reset(['showReturn', 'showCancel', 'returnLines', 'exchangeLines', 'isExchange']);
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    private function selectedSale(): ?Sale
    {
        if (! $this->selectedId) {
            return null;
        }

        return Sale::where('tenant_id', $this->tenant()->id)
            ->with(['items.product', 'payments', 'returns.items', 'customer', 'cashier', 'branch', 'warehouse'])
            ->find($this->selectedId);
    }

    private function initReturnLines(): void
    {
        $sale = $this->selectedSale();
        $this->returnLines = [];
        if (! $sale) {
            return;
        }
        foreach ($sale->items as $item) {
            $batches = StockMovement::where('tenant_id', $this->tenant()->id)
                ->where('reference_type', Sale::class)->where('reference_id', $sale->id)
                ->where('product_id', $item->product_id)->where('variant_id', (int) $item->variant_id)
                ->where('movement_type', StockMovement::SALE_OUT)->pluck('batch_id')->unique()->filter()->all();
            $this->returnLines[$item->id] = [
                'sale_item_id' => $item->id, 'return_qty' => '0', 'restock' => true,
                'batch_id' => 0, 'serials' => '', 'inspection_notes' => '',
                'batches' => Batch::whereIn('id', $batches)->get()->map(fn (Batch $b) => ['id' => $b->id, 'number' => $b->batch_number])->all(),
                'max_qty' => (float) $item->returnableQuantity() / (float) $item->unit_factor,
                'unit' => $item->unit_name, 'name' => $item->product?->name ?? 'Product',
            ];
        }
    }

    public function recordPayment(SaleService $sales): void
    {
        try {
            $sale = $sales->resolveSale($this->tenant(), $this->selectedId);
            $sales->recordPayment($sale, auth()->user(), [
                'payment_method' => $this->payMethod, 'amount' => (float) $this->payAmount,
                'reference' => $this->payReference, 'idempotency_key' => (string) Str::uuid(),
            ]);
            $this->message = 'Payment recorded.';
            $this->reset(['payAmount', 'payReference']);
        } catch (\Throwable $e) {
            $this->surface($e);
        }
    }

    public function cancelSale(SaleService $sales): void
    {
        try {
            $sale = $sales->resolveSale($this->tenant(), $this->selectedId);
            $sales->cancelSale($sale, auth()->user(), $this->cancelReason ?: null);
            $this->message = 'Sale cancelled. Stock was returned through reversal movements.';
            $this->showCancel = false;
        } catch (\Throwable $e) {
            $this->surface($e);
        }
    }

    public function updatedExchangeSearch(): void
    {
        $term = trim($this->exchangeSearch);
        $this->exchangeResults = $term === '' ? [] : Product::where('tenant_id', $this->tenant()->id)->where('status', 'active')
            ->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%")->orWhere('barcode', 'like', "%{$term}%");
            })->orderBy('name')->limit(8)->get()
            ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'price' => (float) $p->selling_price])->all();
    }

    public function addExchangeLine(int $productId): void
    {
        $product = Product::where('tenant_id', $this->tenant()->id)->with('variants')->findOrFail($productId);
        $this->exchangeLines[] = [
            'product_id' => $product->id, 'name' => $product->name, 'variant_id' => 0,
            'variants' => $product->variants->map(fn ($v) => ['id' => $v->id, 'name' => $v->name])->all(),
            'quantity' => '1', 'unit_id' => (int) ($product->unit_id ?? 0),
        ];
        $this->exchangeSearch = '';
        $this->exchangeResults = [];
    }

    public function removeExchangeLine(int $index): void
    {
        unset($this->exchangeLines[$index]);
        $this->exchangeLines = array_values($this->exchangeLines);
    }

    public function submitReturn(SaleService $sales): void
    {
        try {
            $sale = $sales->resolveSale($this->tenant(), $this->selectedId);
            $lines = [];
            foreach ($this->returnLines as $row) {
                if ((float) $row['return_qty'] <= 0) {
                    continue;
                }
                $lines[] = [
                    'sale_item_id' => $row['sale_item_id'], 'quantity' => (float) $row['return_qty'],
                    'restock' => (bool) $row['restock'], 'batch_id' => (int) $row['batch_id'],
                    'serials' => array_values(array_filter(array_map('trim', explode(',', (string) $row['serials'])))),
                    'inspection_notes' => $row['inspection_notes'] ?: null,
                ];
            }
            $data = [
                'lines' => $lines, 'reason' => $this->returnReason ?: null,
                'refund_method' => $this->refundMethod, 'idempotency_key' => (string) Str::uuid(),
            ];
            if ($this->isExchange) {
                if ($this->exchangeLines === []) {
                    $this->addError('exchange', 'Add at least one replacement product for an exchange.');
                    return;
                }
                $newLines = [];
                foreach ($this->exchangeLines as $line) {
                    $newLines[] = [
                        'product_id' => $line['product_id'], 'variant_id' => (int) $line['variant_id'],
                        'unit_id' => (int) $line['unit_id'], 'quantity' => (float) $line['quantity'],
                        'discount_amount' => 0, 'serials' => [],
                    ];
                }
                $result = $sales->exchangeSale($sale, auth()->user(), $data, [
                    'lines' => $newLines, 'payments' => [],
                    'idempotency_key' => (string) Str::uuid(),
                ]);
                $this->message = 'Exchange completed: return '.$result['return']->return_no.' and new invoice '.$result['sale']->invoice_no.'.';
            } else {
                $return = $sales->returnSale($sale, auth()->user(), $data);
                $this->message = 'Return '.$return->return_no.' recorded for ৳'.number_format((float) $return->total_value, 2).'.';
            }
            $this->showReturn = false;
            $this->initReturnLines();
        } catch (\Throwable $e) {
            $this->surface($e);
        }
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
        $salesList = $sales->salesQuery($this->tenant(), auth()->user(), $this->filters())->paginate(15);
        $selected = $this->selectedSale();

        return view('livewire.tenant.sales-manager', [
            'salesList' => $salesList, 'selected' => $selected,
            'branches' => BranchAccess::accessibleBranches(auth()->user())->orderBy('name')->get(),
        ]);
    }
}
