<?php

namespace App\Livewire\Tenant;

use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\SaleService;
use App\Support\Tenancy\TenantContext;
use Livewire\Component;

class PosSettings extends Component
{
    public bool $allowNegativeStock = false;
    public bool $requirePrescriptionRecord = false;
    public string $receiptHeader = '';
    public string $receiptFooter = '';
    public ?string $message = null;

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function mount(): void
    {
        $tenant = $this->tenant();
        $values = TenantSetting::where('tenant_id', $tenant->id)
            ->whereIn('key', ['pos.allow_negative_stock', 'pos.require_prescription_record', 'pos.receipt_header', 'pos.receipt_footer'])
            ->pluck('value', 'key')->all();
        $this->allowNegativeStock = ($values['pos.allow_negative_stock'] ?? '0') === '1';
        $this->requirePrescriptionRecord = ($values['pos.require_prescription_record'] ?? '0') === '1';
        $this->receiptHeader = $values['pos.receipt_header'] ?? '';
        $this->receiptFooter = $values['pos.receipt_footer'] ?? '';
    }

    public function save(SaleService $sales): void
    {
        if (! auth()->user()?->canManageTenant()) {
            abort(403);
        }
        $tenant = $this->tenant();
        $sales->setSetting($tenant, auth()->user(), 'pos.allow_negative_stock', $this->allowNegativeStock ? '1' : '0');
        $sales->setSetting($tenant, auth()->user(), 'pos.require_prescription_record', $this->requirePrescriptionRecord ? '1' : '0');
        $sales->setSetting($tenant, auth()->user(), 'pos.receipt_header', trim($this->receiptHeader));
        $sales->setSetting($tenant, auth()->user(), 'pos.receipt_footer', trim($this->receiptFooter));
        $this->message = 'POS settings saved. Changes are recorded in the audit log.';
    }

    public function render()
    {
        return view('livewire.tenant.pos-settings');
    }
}
