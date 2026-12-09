<?php

namespace App\Livewire\Tenant;

use App\Models\StockBalance;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\InventoryService;
use App\Support\Tenancy\TenantContext;
use Livewire\Component;
use Livewire\WithPagination;

class StockDashboard extends Component
{
    use WithPagination;

    public string $search = '';
    public string $branchFilter = '';
    public string $warehouseFilter = '';
    public bool $lowStockOnly = false;
    public string $movementType = '';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function render(InventoryService $inventory)
    {
        $tenant = $this->tenant();
        $accessibleBranchIds = auth()->user()->accessibleBranchIds();

        $balances = StockBalance::where('tenant_id', $tenant->id)
            ->whereIn('branch_id', $accessibleBranchIds)
            ->with(['product', 'variant', 'batch', 'branch', 'warehouse'])
            ->when($this->branchFilter, fn ($q) => $q->where('branch_id', $this->branchFilter))
            ->when($this->warehouseFilter, fn ($q) => $q->where('warehouse_id', $this->warehouseFilter))
            ->when($this->search, fn ($q) => $q->whereHas('product', fn ($qq) => $qq->where('name', 'like', '%'.$this->search.'%')->orWhere('sku', 'like', '%'.$this->search.'%')))
            ->orderBy('product_id')->paginate(20);

        if ($this->lowStockOnly) {
            $lowIds = $inventory->lowStock($tenant, $this->branchFilter ? (int) $this->branchFilter : null)->pluck('id')->all();
            $balances = StockBalance::where('tenant_id', $tenant->id)->whereIn('id', $lowIds)
                ->with(['product', 'variant', 'batch', 'branch', 'warehouse'])->paginate(20);
        }

        return view('livewire.tenant.stock-dashboard', [
            'balances' => $balances,
            'valuation' => $inventory->valuation($tenant, $this->branchFilter ? (int) $this->branchFilter : null),
            'lowStock' => $inventory->lowStock($tenant, $this->branchFilter ? (int) $this->branchFilter : null),
            'expiredStock' => $inventory->expiredStock($tenant, $this->branchFilter ? (int) $this->branchFilter : null),
            'movements' => $inventory->movementHistoryQuery($tenant, [
                'branch_id' => $this->branchFilter ?: null,
                'movement_type' => $this->movementType ?: null,
            ])->limit(20)->get(),
            'branches' => BranchAccess::accessibleBranches(auth()->user())->orderBy('name')->get(),
            'warehouses' => BranchAccess::accessibleWarehouses(auth()->user())->orderBy('name')->get(),
        ]);
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');

        return $tenant;
    }
}
