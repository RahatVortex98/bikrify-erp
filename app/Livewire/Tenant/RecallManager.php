<?php
namespace App\Livewire\Tenant;
use App\Models\BatchRecall;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
class RecallManager extends Component
{
    use WithFileUploads;
    public ?string $message = null;
    public ?int $productId = null;
    public string $batchNumber = '';
    public string $manufacturer = '';
    public string $reason = '';
    public string $severity = 'medium';
    public string $source = '';
    public $document = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function create(PharmacyService $service): void
    {
        try {
            $recall = $service->createRecall($this->tenant(), auth()->user(), [
                'product_id' => $this->productId, 'batch_number' => $this->batchNumber ?: null,
                'manufacturer' => $this->manufacturer ?: null, 'reason' => $this->reason,
                'severity' => $this->severity, 'source' => $this->source ?: null,
            ]);
            if ($this->document) {
                $service->uploadRecallDocument($recall, auth()->user(), file_get_contents($this->document->getRealPath()), $this->document->getClientOriginalName());
            }
            $this->message = 'Recall '.$recall->reference.' created as a draft. Stock is blocked only once the recall is approved and activated.';
            $this->reset(['productId', 'batchNumber', 'manufacturer', 'reason', 'source', 'document']);
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function transition(int $id, string $action, PharmacyService $service): void
    {
        try {
            $recall = BatchRecall::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            match ($action) {
                'submit' => $service->submitRecall($recall, auth()->user()),
                'approve' => $service->approveRecall($recall, auth()->user()),
                'activate' => $service->activateRecall($recall, auth()->user()),
                'complete' => $service->completeRecall($recall, auth()->user()),
                'cancel' => $service->cancelRecall($recall, auth()->user()),
                default => throw ValidationException::withMessages(['action' => 'Unknown action.']),
            };
            $this->message = 'Recall '.$action.'d.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render()
    {
        return view('livewire.tenant.recall-manager', [
            'recalls' => BatchRecall::where('tenant_id', $this->tenant()->id)->with(['product', 'batch'])->orderByDesc('id')->paginate(10),
            'products' => Product::where('tenant_id', $this->tenant()->id)->orderBy('name')->get(),
        ]);
    }
}
