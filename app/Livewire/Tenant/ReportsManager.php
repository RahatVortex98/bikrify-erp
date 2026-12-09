<?php

namespace App\Livewire\Tenant;

use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\ReportService;
use App\Support\Tenancy\TenantContext;
use Livewire\Component;

class ReportsManager extends Component
{
    public string $from = '';
    public string $to = '';
    public string $branchFilter = '';

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    private function filters(): array
    {
        return array_filter(['from' => $this->from, 'to' => $this->to, 'branch_id' => $this->branchFilter]);
    }

    public function render(ReportService $reports)
    {
        $tenant = $this->tenant();
        $actor = auth()->user();
        $filters = $this->filters();

        return view('livewire.tenant.reports-manager', [
            'branches' => BranchAccess::accessibleBranches($actor)->orderBy('name')->get(),
            'summary' => $reports->grossProfitSummary($tenant, $actor, $filters),
            'daily' => $reports->dailySales($tenant, $actor, $filters),
            'monthly' => $reports->monthlySales($tenant, $actor, $filters),
            'byProduct' => $reports->salesByProduct($tenant, $actor, $filters),
            'byCategory' => $reports->salesByCategory($tenant, $actor, $filters),
            'byCustomer' => $reports->salesByCustomer($tenant, $actor, $filters),
            'byCashier' => $reports->salesByCashier($tenant, $actor, $filters),
            'byBranch' => $reports->salesByBranch($tenant, $actor, $filters),
            'payments' => $reports->paymentMethodBreakdown($tenant, $actor, $filters),
            'discountsTax' => $reports->discountsAndTax($tenant, $actor, $filters),
            'returns' => $reports->returnsAndRefunds($tenant, $actor, $filters),
            'dues' => $reports->outstandingDues($tenant, $actor, $filters),
        ]);
    }
}
