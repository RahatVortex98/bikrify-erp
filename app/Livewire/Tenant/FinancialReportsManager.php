<?php

namespace App\Livewire\Tenant;

use App\Models\Tenant;
use App\Services\FinancialReportService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class FinancialReportsManager extends Component
{
    public string $report = 'trial_balance';
    public string $from = '';
    public string $to = '';
    public string $branchFilter = '';
    public ?string $message = null;
    public ?array $data = null;

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function loadReport(FinancialReportService $reports): void
    {
        try {
            $filters = ['from' => $this->from ?: null, 'to' => $this->to ?: null, 'branch_id' => $this->branchFilter ?: null];
            $this->data = match ($this->report) {
                'trial_balance' => $reports->trialBalance($this->tenant(), auth()->user(), $filters),
                'profit_loss' => $reports->profitAndLoss($this->tenant(), auth()->user(), $filters),
                'balance_sheet' => $reports->balanceSheet($this->tenant(), auth()->user(), $filters),
                'cash_flow' => $reports->cashFlow($this->tenant(), auth()->user(), $filters),
                'ar_aging' => $reports->arAging($this->tenant(), auth()->user(), $filters),
                'ap_aging' => $reports->apAging($this->tenant(), auth()->user(), $filters),
                'cash_book' => $reports->cashBook($this->tenant(), auth()->user(), $filters),
                'bank_book' => $reports->bankBook($this->tenant(), auth()->user(), $filters),
                'branch_report' => $reports->branchReport($this->tenant(), auth()->user(), $filters),
                'journal_register' => ['entries' => $reports->journalRegister($this->tenant(), auth()->user(), $filters)],
                default => null,
            };
            if ($this->data === null) {
                $this->addError('report', 'Unknown report.');
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
        } catch (AuthorizationException $e) {
            $this->addError('permission', $e->getMessage());
        }
    }

    public function exportUrl(): string
    {
        $params = array_filter(['report' => $this->report, 'from' => $this->from, 'to' => $this->to, 'branch_id' => $this->branchFilter]);

        return route('app.accounting.export', $params);
    }

    public function render()
    {
        $branches = \App\Models\Branch::where('tenant_id', $this->tenant()->id)->orderBy('name')->get();

        return view('livewire.tenant.financial-reports-manager', ['branches' => $branches]);
    }
}
