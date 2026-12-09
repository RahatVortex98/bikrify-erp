<?php

namespace App\Livewire\Tenant;

use App\Models\CashBankAccount;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Services\CashBankService;
use App\Services\FinancialReportService;
use App\Services\SupplierService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class PayablesManager extends Component
{
    public ?int $selectedId = null;
    public ?string $message = null;
    public ?array $statement = null;
    public ?array $reconciliation = null;

    public ?int $advanceSupplierId = null;
    public ?int $advanceAccountId = null;
    public string $advanceAmount = '';
    public string $advanceDate = '';
    public ?string $advanceReference = null;

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function mount(): void
    {
        $this->advanceDate = now()->toDateString();
    }

    public function selectSupplier(int $id, FinancialReportService $reports): void
    {
        $supplier = Supplier::where('tenant_id', $this->tenant()->id)->findOrFail($id);
        $this->selectedId = $id;
        $this->statement = $reports->supplierStatement($this->tenant(), auth()->user(), $supplier);
        $this->reconciliation = $reports->supplierReconciliation($this->tenant(), auth()->user(), $supplier);
    }

    public function recordAdvance(CashBankService $service): void
    {
        try {
            $service->recordSupplierAdvance($this->tenant(), auth()->user(), [
                'supplier_id' => $this->advanceSupplierId, 'cash_bank_account_id' => $this->advanceAccountId,
                'amount' => (float) $this->advanceAmount, 'transaction_date' => $this->advanceDate,
                'reference' => $this->advanceReference, 'description' => 'Supplier advance',
            ]);
            $this->message = 'Supplier advance recorded (Dr Supplier Advances / Cr Cash/Bank). Apply it to a purchase with payment method “advance”.';
            $this->reset(['advanceAmount', 'advanceReference']);
            if ($this->selectedId) {
                $this->selectSupplier($this->selectedId, app(FinancialReportService::class));
            }
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                foreach ($e->errors() as $field => $messages) {
                    foreach ((array) $messages as $msg) {
                        $this->addError($field, $msg);
                    }
                }
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function render(SupplierService $suppliers, FinancialReportService $reports)
    {
        $tenant = $this->tenant();
        $list = Supplier::where('tenant_id', $tenant->id)->orderBy('name')->get()->map(function (Supplier $s) use ($tenant, $suppliers) {
            return ['supplier' => $s, 'balance' => $suppliers->balanceDue($tenant, $s)];
        });
        $aging = $reports->apAging($tenant, auth()->user());
        $cashBankAccounts = CashBankAccount::where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get();

        return view('livewire.tenant.payables-manager', [
            'list' => $list, 'aging' => $aging, 'cashBankAccounts' => $cashBankAccounts,
        ]);
    }
}
