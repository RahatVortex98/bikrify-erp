<?php
namespace App\Livewire\Tenant;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

use App\Models\Bom;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductionPlan;
use App\Models\Warehouse;
use App\Services\ManufacturingService;
class PlanManager extends Component
{
    public ?string $message = null;
    public ?int $productId = null;
    public float $plannedQuantity = 1;
    public ?int $branchId = null;
    public ?int $warehouseId = null;
    public ?string $requiredDate = null;
    public ?int $bomId = null;
    public ?int $selectedPlanId = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function create(ManufacturingService $service): void
    {
        try {
            $service->createPlan($this->tenant(), auth()->user(), ['product_id' => $this->productId, 'planned_quantity' => $this->plannedQuantity, 'branch_id' => $this->branchId, 'warehouse_id' => $this->warehouseId, 'required_date' => $this->requiredDate, 'bom_id' => $this->bomId]);
            $this->message = 'Production plan created. Plans never reserve stock.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function transition(int $id, string $action, ManufacturingService $service): void
    {
        try {
            $plan = ProductionPlan::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            if ($action === 'release') { $service->releasePlan($this->tenant(), auth()->user(), $plan); $this->message = 'Plan released as a production order.'; }
            else { $service->transitionPlan($this->tenant(), auth()->user(), $plan, $action); $this->message = 'Plan '.$action.'.'; }
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(ManufacturingService $service)
    {
        $mrp = null; $planned = null;
        if ($this->selectedPlanId) {
            $plan = ProductionPlan::where('tenant_id', $this->tenant()->id)->find($this->selectedPlanId);
            if ($plan) { try { $mrp = $service->materialRequirements($this->tenant(), auth()->user(), $plan); $planned = $service->plannedCost($this->tenant(), auth()->user(), $plan); } catch (ValidationException|AuthorizationException $e) { $this->addError('mrp', $e->getMessage()); } }
        }
        return view('livewire.tenant.plan-manager', [
            'plans' => $service->plansQuery($this->tenant(), auth()->user())->orderByDesc('id')->paginate(10),
            'products' => Product::where('tenant_id', $this->tenant()->id)->orderBy('name')->get(),
            'branches' => Branch::where('tenant_id', $this->tenant()->id)->get(),
            'warehouses' => Warehouse::where('tenant_id', $this->tenant()->id)->get(),
            'boms' => Bom::where('tenant_id', $this->tenant()->id)->where('status', Bom::ACTIVE)->with('product')->get(),
            'mrp' => $mrp, 'planned' => $planned,
        ]);
    }
}
