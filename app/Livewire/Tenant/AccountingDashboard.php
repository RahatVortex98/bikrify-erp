<?php

namespace App\Livewire\Tenant;

use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Services\AccountingService;
use App\Services\CashBankService;
use App\Services\FinancialReportService;
use App\Services\JournalService;
use App\Support\Tenancy\TenantContext;
use Livewire\Component;

class AccountingDashboard extends Component
{
    public ?string $message = null;
    public array $stats = [];
    public $recentJournals = [];

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function mount(FinancialReportService $reports, CashBankService $cashBank, JournalService $journals, AccountingService $accounting): void
    {
        $tenant = $this->tenant();
        $actor = auth()->user();
        $accounting->ensureChartOfAccounts($tenant);
        $from = now()->startOfMonth()->toDateString();
        $to = now()->toDateString();
        $pnl = $reports->profitAndLoss($tenant, $actor, ['from' => $from, 'to' => $to]);
        $tb = $reports->trialBalance($tenant, $actor, ['to' => $to]);
        $cashTotal = 0.0;
        foreach ($cashBank->accountsQuery($tenant)->get() as $account) {
            $cashTotal += $cashBank->balance($account);
        }
        $ar = $reports->arAging($tenant, $actor, ['to' => $to]);
        $ap = $reports->apAging($tenant, $actor, ['to' => $to]);
        $this->stats = [
            'cash' => round($cashTotal, 2),
            'receivable' => $ar['totals']['total'],
            'payable' => $ap['totals']['total'],
            'net_profit_month' => $pnl['net_profit'],
            'trial_balanced' => $tb['balanced'],
            'trial_debit' => $tb['total_debit'],
            'trial_credit' => $tb['total_credit'],
        ];
        $this->recentJournals = JournalEntry::where('tenant_id', $tenant->id)->orderByDesc('id')->limit(8)->get();
    }

    public function render()
    {
        return view('livewire.tenant.accounting-dashboard');
    }
}
