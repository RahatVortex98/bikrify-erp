<?php
namespace App\Livewire\Tenant;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

use App\Services\ManufacturingReportService;
use App\Services\ManufacturingService;
class ManufacturingReportsManager extends Component
{
    public string $report = 'orders';
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function render(ManufacturingReportService $reports, ManufacturingService $service)
    {
        $t = $this->tenant(); $u = auth()->user();
        try {
            $data = match ($this->report) {
                'boms' => $reports->bomReport($t, $u),
                'plans' => $reports->planReport($t, $u),
                'orders' => $reports->orderReport($t, $u),
                'consumption' => $reports->consumptionReport($t, $u),
                'shortage' => $reports->shortageReport($t, $u),
                'production' => $reports->productionReport($t, $u),
                'cost' => $reports->costReport($t, $u),
                'wastage' => $reports->wastageReport($t, $u),
                'qc' => $reports->qcReport($t, $u),
                'rework' => $reports->reworkReport($t, $u),
                'branch' => $reports->branchReport($t, $u),
                default => ['rows' => []],
            };
        } catch (ValidationException|AuthorizationException $e) { $data = ['rows' => []]; $this->addError('report', $e->getMessage()); }
        return view('livewire.tenant.manufacturing-reports-manager', ['data' => $data]);
    }
}
