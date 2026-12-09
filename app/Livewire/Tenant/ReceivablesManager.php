<?php

namespace App\Livewire\Tenant;

use App\Models\CashBankAccount;
use App\Models\Customer;
use App\Models\Tenant;
use App\Services\CashBankService;
use App\Services\CustomerService;
use App\Services\FinancialReportService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class ReceivablesManager extends Component
{
    public ?int $selectedId = null;
    public ?string $message = null;
    public ?array $statement = null;

    public ?int $advanceCustomerId = null;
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

    public function selectCustomer(int $id, FinancialReportService $reports): void
    {
        $customer = Customer::where('tenant_id', $this->tenant()->id)->findOrFail($id);
        $this->selectedId = $id;
        $this->statement = $reports->customerStatement($this->tenant(), auth()->user(), $customer);
    }

    public function recordAdvance(CashBankService $service): void
    {
        try {
            $service->recordCustomerAdvance($this->tenant(), auth()->user(), [
                'customer_id' => $this->advanceCustomerId, 'cash_bank_account_id' => $this->advanceAccountId,
                'amount' => (float) $this->advanceAmount, 'transaction_date' => $this->advanceDate,
                'reference' => $this->advanceReference, 'description' => 'Customer advance',
            ]);
            $this->message = 'Customer advance recorded (Dr Cash/Bank / Cr Customer Advances).';
            $this->reset(['advanceAmount', 'advanceReference']);
            if ($this->selectedId) {
                $this->selectCustomer($this->selectedId, app(FinancialReportService::class));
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

    public function render(CustomerService $customers, FinancialReportService $reports)
    {
        $tenant = $this->tenant();
        $list = $customers->customersQuery($tenant)->get()->map(function (Customer $c) use ($tenant, $customers) {
            return ['customer' => $c, 'dues' => $customers->duesBalance($tenant, $c), 'store_credit' => $customers->storeCreditBalance($tenant, $c)];
        });
        $aging = $reports->arAging($tenant, auth()->user());
        $cashBankAccounts = CashBankAccount::where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get();

        return view('livewire.tenant.receivables-manager', [
            'list' => $list, 'aging' => $aging, 'cashBankAccounts' => $cashBankAccounts,
        ]);
    }
}
