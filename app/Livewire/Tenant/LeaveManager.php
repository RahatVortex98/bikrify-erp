<?php
namespace App\Livewire\Tenant;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Services\HrService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class LeaveManager extends Component
{
    public ?string $message = null;
    public string $typeName = '';
    public int $typeDays = 0;
    public bool $typePaid = true;
    public ?int $employeeId = null;
    public ?int $leaveTypeId = null;
    public string $startDate = '';
    public string $endDate = '';
    public ?string $reason = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(): void { $this->startDate = now()->toDateString(); $this->endDate = now()->toDateString(); }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function createType(HrService $service): void
    {
        try { $service->createLeaveType($this->tenant(), auth()->user(), ['name' => $this->typeName, 'days_per_year' => $this->typeDays, 'is_paid' => $this->typePaid]); $this->message = 'Leave type created.'; $this->reset(['typeName', 'typeDays']); }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function request(HrService $service): void
    {
        try {
            $employee = Employee::where('tenant_id', $this->tenant()->id)->findOrFail($this->employeeId);
            $service->requestLeave($employee, auth()->user(), ['leave_type_id' => $this->leaveTypeId, 'start_date' => $this->startDate, 'end_date' => $this->endDate, 'reason' => $this->reason]);
            $this->message = 'Leave request submitted for approval.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function review(int $id, string $status, HrService $service): void
    {
        try { $service->reviewLeave(LeaveRequest::where('tenant_id', $this->tenant()->id)->findOrFail($id), auth()->user(), $status); $this->message = 'Leave request '.$status.'.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(HrService $service)
    {
        $tenant = $this->tenant();
        $types = LeaveType::where('tenant_id', $tenant->id)->orderBy('name')->get();
        $requests = LeaveRequest::where('tenant_id', $tenant->id)->with(['employee', 'leaveType'])->orderByDesc('id')->paginate(15);
        $balances = [];
        foreach ($service->employeesQuery($tenant, auth()->user(), ['status' => 'active'])->get() as $employee) {
            foreach ($types as $type) { $balances[$employee->id][$type->id] = $service->leaveBalance($employee, $type, (int) now()->format('Y')); }
        }
        return view('livewire.tenant.leave-manager', ['types' => $types, 'requests' => $requests, 'balances' => $balances, 'employees' => $service->employeesQuery($tenant, auth()->user(), ['status' => 'active'])->get()]);
    }
}
