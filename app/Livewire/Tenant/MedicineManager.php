<?php
namespace App\Livewire\Tenant;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\Unit;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class MedicineManager extends Component
{
    public ?string $message = null;
    public ?int $productId = null;
    public string $genericName = '';
    public string $strength = '';
    public string $dosageForm = '';
    public string $manufacturer = '';
    public bool $requiresPrescription = false;
    public string $pharmaCategory = '';
    public string $registrationNumber = '';
    public string $storageInstructions = '';
    public bool $temperatureSensitive = false;
    public ?float $packSize = null;
    public ?int $packUnitId = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function selectProduct(int $id): void
    {
        $product = Product::where('tenant_id', $this->tenant()->id)->with('medicineDetail')->findOrFail($id);
        $this->productId = $product->id;
        $this->genericName = $product->generic_name ?? '';
        $this->strength = $product->strength ?? '';
        $this->dosageForm = $product->dosage_form ?? '';
        $this->manufacturer = $product->manufacturer ?? '';
        $this->requiresPrescription = (bool) $product->requires_prescription;
        $d = $product->medicineDetail;
        $this->pharmaCategory = $d?->pharma_category ?? '';
        $this->registrationNumber = $d?->registration_number ?? '';
        $this->storageInstructions = $d?->storage_instructions ?? '';
        $this->temperatureSensitive = (bool) ($d?->temperature_sensitive ?? false);
        $this->packSize = $d?->pack_size ? (float) $d->pack_size : null;
        $this->packUnitId = $d?->pack_unit_id;
    }
    public function save(PharmacyService $service): void
    {
        try {
            $product = Product::where('tenant_id', $this->tenant()->id)->findOrFail($this->productId);
            $service->setMedicineDetails($product, auth()->user(), [
                'generic_name' => $this->genericName ?: null, 'strength' => $this->strength ?: null,
                'dosage_form' => $this->dosageForm ?: null, 'manufacturer' => $this->manufacturer ?: null,
                'requires_prescription' => $this->requiresPrescription,
                'pharma_category' => $this->pharmaCategory ?: null, 'registration_number' => $this->registrationNumber ?: null,
                'storage_instructions' => $this->storageInstructions ?: null, 'temperature_sensitive' => $this->temperatureSensitive,
                'pack_size' => $this->packSize, 'pack_unit_id' => $this->packUnitId,
            ]);
            $this->message = 'Medicine details saved. Past transactions keep their original descriptions.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render()
    {
        return view('livewire.tenant.medicine-manager', [
            'products' => Product::where('tenant_id', $this->tenant()->id)->with('medicineDetail')->orderBy('name')->paginate(15),
            'dosageForms' => PharmacyService::DOSAGE_FORMS,
            'units' => Unit::where('tenant_id', $this->tenant()->id)->orderBy('name')->get(),
        ]);
    }
}
