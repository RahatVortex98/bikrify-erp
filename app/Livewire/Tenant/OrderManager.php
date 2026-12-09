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
use App\Models\ProductionOrder;
use App\Models\Warehouse;
use App\Services\ManufacturingService;
class OrderManager extends Component
{
    public ?string $message = null;
    public ?int $productId = null;
    public float $plannedQuantity = 1;
    public ?int $branchId = null;
    public ?int $warehouseId = null;
    public ?int $bomId = null;
    public ?int $selectedOrderId = null;
    public ?int $issueProductId = null;
    public float $issueQuantity = 1;
    public ?int $issueBatchId = null;
    public ?int $returnProductId = null;
    public float $returnQuantity = 1;
    public float $goodQuantity = 0;
    public float $rejectedQuantity = 0;
    public float $damagedQuantity = 0;
    public string $batchNumber = '';
    public string $costType = 'labour';
    public float $costAmount = 0;
    public bool $costEstimate = false;
    public string $costDescription = '';
    public string $logNote = '';
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    private function order(): ?ProductionOrder { return $this->selectedOrderId ? ProductionOrder::where('tenant_id', $this->tenant()->id)->find($this->selectedOrderId) : null; }
    public function create(ManufacturingService $service): void
    {
        try {
            $order = $service->createOrder($this->tenant(), auth()->user(), ['product_id' => $this->productId, 'planned_quantity' => $this->plannedQuantity, 'branch_id' => $this->branchId, 'warehouse_id' => $this->warehouseId, 'bom_id' => $this->bomId]);
            $this->selectedOrderId = $order->id; $this->message = 'Production order created as a draft.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function transition(string $action, ManufacturingService $service): void
    {
        $order = $this->order(); if (! $order) { return; }
        try { $service->transitionOrder($this->tenant(), auth()->user(), $order, $action); $this->message = 'Order '.$action.'.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function issue(ManufacturingService $service): void
    {
        $order = $this->order(); if (! $order) { return; }
        try { $service->issueMaterial($this->tenant(), auth()->user(), $order, [['product_id' => $this->issueProductId, 'quantity' => $this->issueQuantity, 'batch_id' => $this->issueBatchId]], ['idempotency_key' => 'ui-issue-'.$order->id.'-'.now()->timestamp.'-'.random_int(1000, 9999)]); $this->message = 'Material issued through the stock ledger.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function returnMaterial(ManufacturingService $service): void
    {
        $order = $this->order(); if (! $order) { return; }
        try { $service->returnMaterial($this->tenant(), auth()->user(), $order, [['product_id' => $this->returnProductId, 'quantity' => $this->returnQuantity]]); $this->message = 'Material returned to stock.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function complete(ManufacturingService $service): void
    {
        $order = $this->order(); if (! $order) { return; }
        try { $service->completeProduction($this->tenant(), auth()->user(), $order, ['quantity_good' => $this->goodQuantity, 'quantity_rejected' => $this->rejectedQuantity, 'quantity_damaged' => $this->damagedQuantity, 'batch_number' => $this->batchNumber ?: null], 'ui-complete-'.$order->id.'-'.now()->timestamp.'-'.random_int(1000, 9999)); $this->message = 'Production completed. Finished goods received through the stock ledger.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function recordCost(ManufacturingService $service): void
    {
        $order = $this->order(); if (! $order) { return; }
        try { $service->recordCost($this->tenant(), auth()->user(), $order, ['cost_type' => $this->costType, 'amount' => $this->costAmount, 'is_estimate' => $this->costEstimate, 'description' => $this->costDescription ?: null]); $this->message = $this->costEstimate ? 'Estimated cost recorded (not posted to the ledger).' : 'Cost recorded.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function logNote(ManufacturingService $service): void
    {
        $order = $this->order(); if (! $order) { return; }
        try { $service->logProgress($this->tenant(), auth()->user(), $order, 'note', ['notes' => $this->logNote]); $this->logNote = ''; $this->message = 'Progress note recorded.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function correctCompletion(int $completionId, ManufacturingService $service): void
    {
        try {
            $completion = \App\Models\ProductionCompletion::where('tenant_id', $this->tenant()->id)->findOrFail($completionId);
            $service->correctCompletion($this->tenant(), auth()->user(), $completion); $this->message = 'Completion corrected: finished-goods journal reversed and stock removed. History preserved.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(ManufacturingService $service)
    {
        $order = $this->order()?->load(['issues.product', 'completions', 'costs', 'logs']);
        $variance = null; $remaining = null; $planned = null;
        if ($order) { try { $variance = $service->variance($this->tenant(), auth()->user(), $order); $remaining = $service->remainingRequired($order); $planned = $service->plannedCost($this->tenant(), auth()->user(), $order); } catch (ValidationException|AuthorizationException $e) { $this->addError('detail', $e->getMessage()); } }
        return view('livewire.tenant.order-manager', [
            'orders' => $service->ordersQuery($this->tenant(), auth()->user())->orderByDesc('id')->paginate(10),
            'products' => Product::where('tenant_id', $this->tenant()->id)->orderBy('name')->get(),
            'branches' => Branch::where('tenant_id', $this->tenant()->id)->get(),
            'warehouses' => Warehouse::where('tenant_id', $this->tenant()->id)->get(),
            'boms' => Bom::where('tenant_id', $this->tenant()->id)->whereIn('status', [Bom::APPROVED, Bom::ACTIVE])->with('product')->get(),
            'order' => $order, 'variance' => $variance, 'remaining' => $remaining, 'planned' => $planned,
        ]);
    }
}
