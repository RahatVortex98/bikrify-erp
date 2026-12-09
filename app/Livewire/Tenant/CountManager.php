<?php

namespace App\Livewire\Tenant;

use App\Models\Product;
use App\Models\StockCount;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\InventoryService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class CountManager extends Component
{
    use WithPagination;

    public ?int $branch_id = null;
    public ?int $warehouse_id = null;
    public ?string $notes = null;
    public array $lines = [];
    public array $counted = [];
    public ?string $message = null;

    public function addLine(): void
    {
        $this->lines[] = ['product_id' => null, 'variant_id' => 0, 'batch_id' => 0, 'batch_number' => null];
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
        ]);
        try {
            $inventory->createCount($tenant, auth()->user(), [
                'branch_id' => $this->branch_id, 'warehouse_id' => $this->warehouse_id,
                'notes' => $this->notes, 'lines' => $this->lines,
            ]);
            $this->message = 'Count created with system quantities snapshotted. Enter counted quantities and complete it.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->addError('form', $e->getMessage());
            return;
        }
        $this->lines = [];
        $this->notes = null;
    }

    public function complete(int $id, InventoryService $inventory): void
    {
        $tenant = $this->tenant();
        $count = StockCount::where('tenant_id', $tenant->id)->with('items')->findOrFail($id);
        $quantities = [];
        foreach ($count->items as $item) {
            if (! isset($this->counted[$item->id]) || $this->counted[$item->id] === '') {
                $this->addError('form', 'Every line needs a counted quantity.');
                return;
            }
            $quantities[$item->id] = (float) $this->counted[$item->id];
        }
        try {
            $inventory->completeCount($count, auth()->user(), $quantities);
            $this->message = 'Count completed; variances were posted as count movements. History was not edited.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function cancel(int $id, InventoryService $inventory): void
    {
        $tenant = $this->tenant();
        $count = StockCount::where('tenant_id', $tenant->id)->findOrFail($id);
        try {
            $inventory->cancelCount($count, auth()->user());
            $this->message = 'Count cancelled.';
        } catch (ValidationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function render()
    {
        $tenant = $this->tenant();
        $user = auth()->user();

        return view('livewire.tenant.count-manager', [
            'counts' => StockCount::where('tenant_id', $tenant->id)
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
