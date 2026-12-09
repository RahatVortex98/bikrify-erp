<?php

namespace App\Livewire\Tenant;

use App\Models\Batch;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\InventoryService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class TransferManager extends Component
{
    use WithPagination;

    public ?int $from_branch_id = null;
    public ?int $from_warehouse_id = null;
    public ?int $to_branch_id = null;
    public ?int $to_warehouse_id = null;
    public ?string $notes = null;
    public array $lines = [];
    public ?string $message = null;

    public function addLine(): void
    {
        $this->lines[] = ['product_id' => null, 'variant_id' => 0, 'batch_id' => 0, 'batch_number' => null, 'quantity' => ''];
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
            'from_branch_id' => ['required', 'integer'],
            'from_warehouse_id' => ['required', 'integer'],
            'to_branch_id' => ['required', 'integer'],
            'to_warehouse_id' => ['required', 'integer'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        try {
            $inventory->createTransfer($tenant, auth()->user(), [
                'from_branch_id' => $this->from_branch_id, 'from_warehouse_id' => $this->from_warehouse_id,
                'to_branch_id' => $this->to_branch_id, 'to_warehouse_id' => $this->to_warehouse_id,
                'notes' => $this->notes, 'lines' => $this->lines,
            ]);
            $this->message = 'Transfer created as draft.';
        } catch (ValidationException|AuthorizationException $e) {
            $this->addError('form', $e->getMessage());
            return;
        }
        $this->lines = [];
        $this->notes = null;
    }

    public function approve(int $id, InventoryService $inventory): void
    {
        $this->transition($id, $inventory, 'approveTransfer', 'Transfer approved; stock is now reserved at the source.');
    }

    public function complete(int $id, InventoryService $inventory): void
    {
        $this->transition($id, $inventory, 'completeTransfer', 'Transfer completed; stock moved.');
    }

    public function cancel(int $id, InventoryService $inventory): void
    {
        $this->transition($id, $inventory, 'cancelTransfer', 'Transfer cancelled; reservations released.');
    }

    private function transition(int $id, InventoryService $inventory, string $method, string $okMessage): void
    {
        $tenant = $this->tenant();
        $transfer = StockTransfer::where('tenant_id', $tenant->id)->findOrFail($id);
        try {
            $inventory->$method($transfer, auth()->user());
            $this->message = $okMessage;
        } catch (ValidationException|AuthorizationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function render()
    {
        $tenant = $this->tenant();
        $user = auth()->user();

        return view('livewire.tenant.transfer-manager', [
            'transfers' => StockTransfer::where('tenant_id', $tenant->id)
                ->with(['items.product', 'items.variant', 'items.batch', 'fromBranch', 'toBranch', 'fromWarehouse', 'toWarehouse'])
                ->orderByDesc('id')->paginate(10),
            'branches' => BranchAccess::accessibleBranches($user)->orderBy('name')->get(),
            'warehouses' => BranchAccess::accessibleWarehouses($user)->with('branch')->orderBy('name')->get(),
            'products' => Product::where('tenant_id', $tenant->id)->where('status', 'active')->with('variants')->orderBy('name')->get(),
            'batches' => Batch::where('tenant_id', $tenant->id)->orderBy('batch_number')->get(),
        ]);
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');

        return $tenant;
    }
}
