<?php
namespace App\Livewire\Tenant;
use App\Models\Branch;
use App\Models\Tenant;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Livewire\Component;
class PharmacyReportsManager extends Component
{
    public string $from = '';
    public string $to = '';
    public ?int $branchId = null;
    public int $warningDays = 90;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(PharmacyService $service): void { $this->warningDays = $service->settings($this->tenant())['expiry_warning_days']; }
    public function render(PharmacyService $service)
    {
        $filters = ['from' => $this->from ?: null, 'to' => $this->to ?: null, 'branch_id' => $this->branchId, 'warning_days' => $this->warningDays];
        $expiry = $service->expiryReport($this->tenant(), auth()->user(), $filters);
        $blocked = $service->blockedStockReport($this->tenant(), auth()->user(), $filters);
        return view('livewire.tenant.pharmacy-reports-manager', [
            'batchStock' => $service->batchStockReport($this->tenant(), auth()->user(), $filters),
            'nearExpiry' => $expiry['near_expiry'], 'expired' => $expiry['expired'],
            'recalled' => $blocked['recalled'], 'quarantined' => $blocked['quarantined'],
            'medicineSales' => $service->medicineSalesReport($this->tenant(), auth()->user(), $filters),
            'genericSales' => $service->genericSalesReport($this->tenant(), auth()->user(), $filters),
            'dispensings' => $service->dispensingReport($this->tenant(), auth()->user(), $filters),
            'partialPrescriptions' => $service->partialPrescriptionsReport($this->tenant(), auth()->user(), $filters),
            'purchases' => $service->supplierMedicinePurchases($this->tenant(), auth()->user(), $filters),
            'quarantineAudit' => $service->quarantineAuditReport($this->tenant(), auth()->user(), $filters),
            'branches' => Branch::where('tenant_id', $this->tenant()->id)->orderBy('name')->get(),
        ]);
    }
}
