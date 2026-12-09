<?php
namespace App\Livewire\Tenant;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\SalaryAdvance;
use App\Models\Tenant;
use App\Services\HrService;
use App\Services\PayrollService;
use App\Support\Tenancy\TenantContext;
use Livewire\Component;
class HrDashboard extends Component
{
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function render(HrService $hr, PayrollService $payroll)
    {
        $tenant = $this->tenant();
        $hr->requireHr($tenant, auth()->user());
        $hr->requirePermission(auth()->user(), 'hr.view');
        $today = now()->toDateString();
        return view('livewire.tenant.hr-dashboard', [
            'activeEmployees' => Employee::where('tenant_id', $tenant->id)->where('status', Employee::ACTIVE)->count(),
            'presentToday' => AttendanceRecord::where('tenant_id', $tenant->id)->where('work_date', $today)->whereIn('status', [AttendanceRecord::PRESENT, AttendanceRecord::LATE])->count(),
            'pendingLeave' => LeaveRequest::where('tenant_id', $tenant->id)->where('status', LeaveRequest::PENDING)->count(),
            'draftRuns' => PayrollRun::where('tenant_id', $tenant->id)->where('status', PayrollRun::DRAFT)->count(),
            'outstandingAdvances' => SalaryAdvance::where('tenant_id', $tenant->id)->whereIn('status', [SalaryAdvance::PAID, SalaryAdvance::PARTIALLY_RECOVERED])->get()->sum(fn ($a) => (float) $a->outstanding()),
            'recentRuns' => $payroll->runsQuery($tenant, auth()->user())->limit(5)->get(),
        ]);
    }
}
