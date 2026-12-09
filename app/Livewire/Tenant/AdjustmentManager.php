<?php

namespace App\Livewire\Tenant;

use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\InventoryService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class AdjustmentManager extends Component
{
    use WithPagination;

    public ?int $branch_id = null;
    public ?int $warehouse_id = null;
    public ?string $reason = null;
    public array $lines = [];
    public ?string $message = null;

    public function addLine(): void
    {
        $this->lines[] = ['product_id' => null, 'variant_id' => 0, 'batch_id' => 0, 'batch_number' => null, 'quantity_change' => '', 'unit_cost' => '', 'reason' => null];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function create(InventoryService $inventory): void
    {
        $tenant = $this->tenant();
        $this->validate([
            'branch_id' => ['required', 'integer'],
            'warehouse_id' => ['required', 'integer'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.quantity_change' => ['required', 'numeric', 'not_in:0'],
        ]);
        try {
            $inventory->createAdjustment($tenant, auth()->user(), [
                'branch_id' => $this->branch_id, 'warehouse_id' => $this->warehouse_id,
                'reason' => $this->reason, 'lines' => $this->lines,
            ]);
            $this->message = 'Adjustment created as draft. Approve it to post the movements.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->addError('form', $e->getMessage());
            return;
        }
        $this->lines = [];
        $this->reason = null;
    }

    public function approve(int $id, InventoryService $inventory): void
    {
        $tenant = $this->tenant();
        $adjustment = StockAdjustment::where('tenant_id', $tenant->id)->findOrFail($id);
        try {
            $inventory->approveAdjustment($adjustment, auth()->user());
            $this->message = 'Adjustment approved and posted to the ledger.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function cancel(int $id, InventoryService $inventory): void
    {
        $tenant = $this->tenant();
        $adjustment = StockAdjustment::where('tenant_id', $tenant->id)->findOrFail($id);
        try {
            $inventory->cancelAdjustment($adjustment, auth()->user());
            $this->message = 'Adjustment cancelled.';
        } catch (ValidationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function render()
    {
        $tenant = $this->tenant();
        $user = auth()->user();

        return view('livewire.tenant.adjustment-manager', [
            'adjustments' => StockAdjustment::where('tenant_id', $tenant->id)
                ->with(['items.product', 'items.variant', 'items.batch', 'branch', 'warehouse'])
                ->orderByDesc('id')->paginate(10),
            'branches' => BranchAccess::accessibleBranches($user)->orderBy('name')->get(),
            'warehouses' => BranchAccess::accessibleWarehouses($user)->with('branch')->orderBy('name')->get(),
            'products' => Product::where('tenant_id', $tenant->id)->where('status', 'active')->with('variants')->orderBy('name')->get(),
        ]);
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');

        return $tenant;
    }
}
