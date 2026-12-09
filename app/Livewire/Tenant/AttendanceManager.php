<?php
namespace App\Livewire\Tenant;
use App\Models\Employee;
use App\Models\Tenant;
use App\Services\HrService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class AttendanceManager extends Component
{
    public string $month = '';
    public ?int $employeeId = null;
    public string $workDate = '';
    public string $status = 'present';
    public ?string $checkIn = null;
    public ?string $checkOut = null;
    public ?string $message = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(): void { $this->month = now()->format('Y-m'); $this->workDate = now()->toDateString(); }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function record(HrService $service): void
    {
        try {
            $employee = Employee::where('tenant_id', $this->tenant()->id)->findOrFail($this->employeeId);
            $service->recordAttendance($employee, auth()->user(), ['work_date' => $this->workDate, 'status' => $this->status, 'check_in' => $this->checkIn, 'check_out' => $this->checkOut]);
            $this->message = 'Attendance recorded.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(HrService $service)
    {
        $tenant = $this->tenant();
        $start = $this->month.'-01';
        $end = \Carbon\Carbon::parse($start)->endOfMonth()->toDateString();
        $employees = $service->employeesQuery($tenant, auth()->user(), ['status' => 'active'])->get();
        $summaries = [];
        foreach ($employees as $employee) { $summaries[$employee->id] = $service->attendanceSummary($employee, $start, $end); }
        $records = \App\Models\AttendanceRecord::where('tenant_id', $tenant->id)->whereBetween('work_date', [$start, $end])->with('employee')->orderByDesc('work_date')->limit(50)->get();
        return view('livewire.tenant.attendance-manager', ['employees' => $employees, 'summaries' => $summaries, 'records' => $records, 'start' => $start, 'end' => $end]);
    }
}
