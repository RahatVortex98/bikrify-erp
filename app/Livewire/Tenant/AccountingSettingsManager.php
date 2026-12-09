<?php

namespace App\Livewire\Tenant;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Services\AccountingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class AccountingSettingsManager extends Component
{
    public ?string $message = null;

    public string $fyName = '';
    public string $fyStart = '';
    public string $fyEnd = '';

    public string $taxName = '';
    public string $taxRate = '';
    public ?int $taxAccountId = null;
    public string $taxFrom = '';

    public string $mappingKey = '';
    public ?int $mappingAccountId = null;

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    private function surface(ValidationException $e): void
    {
        foreach ($e->errors() as $field => $messages) {
            foreach ((array) $messages as $msg) {
                $this->addError($field, $msg);
            }
        }
    }

    public function createFiscalYear(AccountingService $service): void
    {
        try {
            $service->createFiscalYear($this->tenant(), auth()->user(), [
                'name' => $this->fyName, 'start_date' => $this->fyStart, 'end_date' => $this->fyEnd,
            ]);
            $this->message = 'Fiscal year created with monthly periods.';
            $this->reset(['fyName', 'fyStart', 'fyEnd']);
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function lockPeriod(int $id, AccountingService $service): void
    {
        $period = AccountingPeriod::where('tenant_id', $this->tenant()->id)->findOrFail($id);
        $service->lockPeriod($period, auth()->user());
        $this->message = 'Period '.$period->name.' locked. Postings into it are now rejected.';
    }

    public function unlockPeriod(int $id, AccountingService $service): void
    {
        $period = AccountingPeriod::where('tenant_id', $this->tenant()->id)->findOrFail($id);
        $service->unlockPeriod($period, auth()->user());
        $this->message = 'Period '.$period->name.' unlocked.';
    }

    public function saveMapping(AccountingService $service): void
    {
        try {
            $service->setMapping($this->tenant(), auth()->user(), $this->mappingKey, (int) $this->mappingAccountId);
            $this->message = 'Account mapping updated.';
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function createTaxRate(AccountingService $service): void
    {
        try {
            $service->requirePermission(auth()->user(), 'accounting.accounts.manage');
            $account = Account::where('tenant_id', $this->tenant()->id)->findOrFail($this->taxAccountId);
            TaxRate::create([
                'tenant_id' => $this->tenant()->id, 'name' => $this->taxName, 'rate' => (float) $this->taxRate,
                'account_id' => $account->id, 'effective_from' => $this->taxFrom, 'is_active' => true,
            ]);
            $this->message = 'Tax rate saved. Rates are configuration only; no tax compliance is claimed.';
            $this->reset(['taxName', 'taxRate', 'taxFrom']);
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function initializeAccounting(AccountingService $service): void
    {
        try {
            $created = $service->initializeAccounting($this->tenant(), auth()->user());
            $this->message = 'Accounting defaults checked. Created: '.json_encode($created).' Existing records, custom settings, journals and balances were not changed.';
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function closeFiscalYear(int $id, AccountingService $service): void
    {
        try {
            $fy = FiscalYear::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->closeFiscalYear($fy, auth()->user());
            $this->message = 'Fiscal year '.$fy->name.' closed: income and expense accounts were transferred to Retained Earnings and all periods are locked.';
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function reopenFiscalYear(int $id, AccountingService $service): void
    {
        try {
            $fy = FiscalYear::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->reopenFiscalYear($fy, auth()->user());
            $this->message = 'Fiscal year '.$fy->name.' reopened: the closing entry was reversed (never deleted) and periods are unlocked.';
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function toggleTaxRate(int $id): void
    {
        $rate = TaxRate::where('tenant_id', $this->tenant()->id)->findOrFail($id);
        $rate->update(['is_active' => ! $rate->is_active]);
    }

    public function render(AccountingService $service)
    {
        $tenant = $this->tenant();
        $service->ensureChartOfAccounts($tenant);
        $fiscalYears = FiscalYear::where('tenant_id', $tenant->id)->with('periods')->orderByDesc('start_date')->get();
        $mappings = AccountMapping::where('tenant_id', $tenant->id)->with('account')->orderBy('key')->get();
        $taxRates = TaxRate::where('tenant_id', $tenant->id)->with('account')->orderByDesc('effective_from')->get();
        $accounts = Account::where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('code')->get();

        return view('livewire.tenant.accounting-settings-manager', [
            'fiscalYears' => $fiscalYears, 'mappings' => $mappings, 'taxRates' => $taxRates,
            'accounts' => $accounts, 'mappingKeys' => AccountMapping::KEYS,
        ]);
    }
}
