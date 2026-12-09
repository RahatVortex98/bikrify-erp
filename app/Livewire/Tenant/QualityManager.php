<?php
namespace App\Livewire\Tenant;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

use App\Models\ProductionOrder;
use App\Models\QualityInspection;
use App\Models\QualityTemplate;
use App\Models\ReworkOrder;
use App\Models\ScrapRecord;
use App\Services\QualityService;
class QualityManager extends Component
{
    public ?string $message = null;
    public string $templateName = '';
    public string $templateStage = 'finished_goods';
    public string $checkpointNames = '';
    public ?int $orderId = null;
    public ?int $templateId = null;
    public string $stage = 'finished_goods';
    public ?int $inspectionId = null;
    public string $inspectionStatus = 'passed';
    public array $results = [];
    public ?int $reworkOrderId = null;
    public float $reworkQuantity = 1;
    public string $reworkReason = '';
    public ?int $scrapOrderId = null;
    public ?int $scrapProductId = null;
    public float $scrapQuantity = 1;
    public string $scrapReason = '';
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function createTemplate(QualityService $service): void
    {
        try {
            $checkpoints = array_values(array_filter(array_map(fn ($n) => ['name' => trim($n)], explode("\n", $this->checkpointNames)), fn ($c) => $c['name'] !== ''));
            $service->createTemplate($this->tenant(), auth()->user(), ['name' => $this->templateName, 'stage' => $this->templateStage, 'checkpoints' => $checkpoints]);
            $this->message = 'Quality template created.'; $this->templateName = ''; $this->checkpointNames = '';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function createInspection(QualityService $service): void
    {
        try {
            $order = ProductionOrder::where('tenant_id', $this->tenant()->id)->findOrFail($this->orderId);
            $service->createInspection($this->tenant(), auth()->user(), $order, ['quality_template_id' => $this->templateId, 'stage' => $this->stage]);
            $this->message = 'Inspection created (pending).';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function recordInspection(QualityService $service): void
    {
        try {
            $inspection = QualityInspection::where('tenant_id', $this->tenant()->id)->findOrFail($this->inspectionId);
            $results = [];
            foreach ($this->results as $cpId => $passed) { $results[] = ['quality_checkpoint_id' => (int) $cpId, 'passed' => (bool) $passed]; }
            $service->recordInspection($this->tenant(), auth()->user(), $inspection, ['status' => $this->inspectionStatus, 'results' => $results]);
            $this->message = 'Inspection recorded as '.$this->inspectionStatus.'.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function createRework(QualityService $service): void
    {
        try {
            $order = ProductionOrder::where('tenant_id', $this->tenant()->id)->findOrFail($this->reworkOrderId);
            $completion = $order->completions()->orderByDesc('id')->first();
            $service->createReworkOrder($this->tenant(), auth()->user(), $order, ['production_completion_id' => $completion?->id, 'quantity' => $this->reworkQuantity, 'reason' => $this->reworkReason]);
            $this->message = 'Rework order created.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function transitionRework(int $id, string $action, QualityService $service): void
    {
        try { $service->transitionRework($this->tenant(), auth()->user(), ReworkOrder::where('tenant_id', $this->tenant()->id)->findOrFail($id), $action); $this->message = 'Rework '.$action.'.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function completeRework(int $id, QualityService $service): void
    {
        try { $service->completeRework($this->tenant(), auth()->user(), ReworkOrder::where('tenant_id', $this->tenant()->id)->findOrFail($id), 'ui-rework-'.$id.'-'.now()->timestamp); $this->message = 'Rework completed. Recovered goods received in quarantine pending QC.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function recordScrap(QualityService $service): void
    {
        try {
            $order = ProductionOrder::where('tenant_id', $this->tenant()->id)->findOrFail($this->scrapOrderId);
            $service->recordScrap($this->tenant(), auth()->user(), $order, ['product_id' => $this->scrapProductId, 'quantity' => $this->scrapQuantity, 'reason' => $this->scrapReason]);
            $this->message = 'Scrap recorded through the stock ledger.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render()
    {
        $t = $this->tenant();
        return view('livewire.tenant.quality-manager', [
            'templates' => QualityTemplate::where('tenant_id', $t->id)->with('checkpoints')->orderByDesc('id')->get(),
            'inspections' => QualityInspection::where('tenant_id', $t->id)->with(['order', 'template', 'results'])->orderByDesc('id')->paginate(10),
            'reworks' => ReworkOrder::where('tenant_id', $t->id)->with('order')->orderByDesc('id')->get(),
            'scraps' => ScrapRecord::where('tenant_id', $t->id)->with(['product', 'order'])->orderByDesc('id')->limit(10)->get(),
            'orders' => ProductionOrder::where('tenant_id', $t->id)->orderByDesc('id')->limit(20)->get(),
            'products' => \App\Models\Product::where('tenant_id', $t->id)->orderBy('name')->get(),
        ]);
    }
}
