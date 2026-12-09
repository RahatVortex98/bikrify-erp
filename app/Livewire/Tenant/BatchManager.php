<?php
namespace App\Livewire\Tenant;
use App\Models\Batch;
use App\Models\Tenant;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class BatchManager extends Component
{
    public ?string $message = null;
    public string $statusFilter = '';
    public string $search = '';
    public ?int $selectedBatchId = null;
    public string $quarantineReason = '';
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function quarantine(int $id, PharmacyService $service): void
    {
        try { $service->quarantineBatch(Batch::where('tenant_id', $this->tenant()->id)->findOrFail($id), auth()->user(), $this->quarantineReason); $this->message = 'Batch quarantined. It can no longer be sold.'; $this->quarantineReason = ''; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function release(int $id, PharmacyService $service): void
    {
        try { $service->releaseBatch(Batch::where('tenant_id', $this->tenant()->id)->findOrFail($id), auth()->user()); $this->message = 'Batch released for sale.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(PharmacyService $service)
    {
        $batches = $service->batchesQuery($this->tenant(), auth()->user(), ['status' => $this->statusFilter ?: null, 'search' => $this->search ?: null])->paginate(15);
        $trace = null;
        if ($this->selectedBatchId) {
            $batch = Batch::where('tenant_id', $this->tenant()->id)->find($this->selectedBatchId);
            $trace = $batch ? $service->batchTraceability($batch) : null;
        }
        return view('livewire.tenant.batch-manager', ['batches' => $batches, 'trace' => $trace, 'service' => $service]);
    }
}
