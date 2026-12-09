<?php
namespace App\Livewire\Tenant;
use App\Models\Branch;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
class PrescriptionManager extends Component
{
    use WithFileUploads;
    public ?string $message = null;
    public string $statusFilter = '';
    public ?int $branchId = null;
    public string $patientName = '';
    public string $patientContact = '';
    public string $prescriberName = '';
    public string $prescriptionDate = '';
    public string $validUntil = '';
    public string $notes = '';
    public array $items = [];
    public $attachment = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(): void { $this->prescriptionDate = now()->toDateString(); $this->branchId = auth()->user()->accessibleBranchIds()[0] ?? null; $this->items = [['product_id' => null, 'quantity_prescribed' => 1, 'strength' => '', 'dosage_instructions' => '', 'frequency' => '', 'duration' => '']]; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function addItem(): void { $this->items[] = ['product_id' => null, 'quantity_prescribed' => 1, 'strength' => '', 'dosage_instructions' => '', 'frequency' => '', 'duration' => '']; }
    public function create(PharmacyService $service): void
    {
        try {
            $rx = $service->createPrescription($this->tenant(), auth()->user(), [
                'branch_id' => $this->branchId, 'patient_name' => $this->patientName, 'patient_contact' => $this->patientContact ?: null,
                'prescriber_name' => $this->prescriberName, 'prescription_date' => $this->prescriptionDate,
                'valid_until' => $this->validUntil ?: null, 'notes' => $this->notes ?: null, 'items' => $this->items,
            ]);
            if ($this->attachment) {
                $this->validate(['attachment' => 'file|mimes:pdf,jpg,jpeg,png|max:5120']);
                $service->uploadPrescriptionAttachment($rx, auth()->user(), file_get_contents($this->attachment->getRealPath()), $this->attachment->getClientOriginalName());
            }
            $this->message = 'Prescription '.$rx->reference.' created as a draft. Uploading a prescription does not validate it — verification is a separate authorized step.';
            $this->reset(['patientName', 'patientContact', 'prescriberName', 'notes', 'validUntil', 'attachment']);
            $this->items = [['product_id' => null, 'quantity_prescribed' => 1, 'strength' => '', 'dosage_instructions' => '', 'frequency' => '', 'duration' => '']];
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function transition(int $id, string $action, PharmacyService $service): void
    {
        try {
            $rx = Prescription::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            match ($action) {
                'submit' => $service->submitPrescription($rx, auth()->user()),
                'verify' => $service->verifyPrescription($rx, auth()->user()),
                'reject' => $service->rejectPrescription($rx, auth()->user(), 'Rejected by pharmacist review.'),
                'cancel' => $service->cancelPrescription($rx, auth()->user()),
                default => throw ValidationException::withMessages(['action' => 'Unknown action.']),
            };
            $this->message = 'Prescription '.$action.'ed.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(PharmacyService $service)
    {
        return view('livewire.tenant.prescription-manager', [
            'prescriptions' => $service->prescriptionsQuery($this->tenant(), auth()->user(), ['status' => $this->statusFilter ?: null, 'branch_id' => $this->branchId])->paginate(10),
            'branches' => Branch::where('tenant_id', $this->tenant()->id)->orderBy('name')->get(),
            'products' => Product::where('tenant_id', $this->tenant()->id)->where('status', 'active')->orderBy('name')->get(),
        ]);
    }
}
