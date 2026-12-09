<?php

namespace App\Livewire\Tenant;

use App\Models\Account;
use App\Models\Tenant;
use App\Services\FinancialReportService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class LedgerManager extends Component
{
    public ?int $accountId = null;
    public string $from = '';
    public string $to = '';
    public string $branchFilter = '';
    public ?string $message = null;
    public ?array $ledger = null;

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function loadLedger(FinancialReportService $reports): void
    {
        try {
            $account = Account::where('tenant_id', $this->tenant()->id)->findOrFail($this->accountId);
            $this->ledger = $reports->accountLedger($this->tenant(), auth()->user(), $account, [
                'from' => $this->from ?: null, 'to' => $this->to ?: null,
                'branch_id' => $this->branchFilter ?: null,
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
        }
    }

    public function render()
    {
        $accounts = Account::where('tenant_id', $this->tenant()->id)->orderBy('code')->get();
        $branches = \App\Models\Branch::where('tenant_id', $this->tenant()->id)->orderBy('name')->get();

        return view('livewire.tenant.ledger-manager', ['accounts' => $accounts, 'branches' => $branches]);
    }
}
