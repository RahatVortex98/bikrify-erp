<?php
namespace App\Livewire\Tenant;
use App\Models\Tenant;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class PharmacySettingsManager extends Component
{
    public ?string $message = null;
    public int $expiryWarningDays = 90;
    public int $prescriptionValidityDays = 30;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(PharmacyService $service): void { $s = $service->settings($this->tenant()); $this->expiryWarningDays = $s['expiry_warning_days']; $this->prescriptionValidityDays = $s['prescription_validity_days']; }
    public function save(PharmacyService $service): void
    {
        try { $service->saveSettings($this->tenant(), auth()->user(), ['expiry_warning_days' => $this->expiryWarningDays, 'prescription_validity_days' => $this->prescriptionValidityDays]); $this->message = 'Pharmacy settings saved.'; }
        catch (ValidationException|AuthorizationException $e) { $this->addError('settings', $e->getMessage()); }
    }
    public function render() { return view('livewire.tenant.pharmacy-settings-manager'); }
}
