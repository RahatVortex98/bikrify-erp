<?php
namespace App\Livewire\Tenant;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Services\HrService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
class EmployeeManager extends Component
{
    use WithFileUploads;
    public string $search = '';
    public string $statusFilter = '';
    public ?string $message = null;
    public string $code = '';
    public string $name = '';
    public ?int $branchId = null;
    public ?int $departmentId = null;
    public ?int $designationId = null;
    public ?int $userId = null;
    public string $phone = '';
    public ?string $email = null;
    public string $joiningDate = '';
    public string $employmentType = 'full_time';
    public ?int $selectedId = null;
    public ?int $deptId = null;
    public string $deptName = '';
    public string $desigTitle = '';
    public ?int $desigDeptId = null;
    public string $structFrom = '';
    public ?string $structTo = null;
    public string $basicSalary = '';
    public array $components = [];
    public ?string $docName = null;
    public $docFile = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(): void { $this->joiningDate = now()->toDateString(); $this->structFrom = now()->toDateString(); $this->components = [['kind' => 'earning', 'name' => '', 'calculation' => 'fixed', 'amount' => '']]; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function createEmployee(HrService $service): void
    {
        try {
            $service->createEmployee($this->tenant(), auth()->user(), ['branch_id' => $this->branchId, 'department_id' => $this->departmentId, 'designation_id' => $this->designationId, 'user_id' => $this->userId, 'employee_code' => $this->code, 'name' => $this->name, 'phone' => $this->phone, 'email' => $this->email, 'joining_date' => $this->joiningDate, 'employment_type' => $this->employmentType]);
            $this->message = 'Employee created.'; $this->reset(['code', 'name', 'phone', 'email']);
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function selectEmployee(int $id): void { $this->selectedId = $id; }
    public function setStatus(int $id, string $status, HrService $service): void
    {
        try { $service->setEmployeeStatus(Employee::where('tenant_id', $this->tenant()->id)->findOrFail($id), auth()->user(), $status); $this->message = 'Employee status updated.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function createDepartment(HrService $service): void
    {
        try { $service->createDepartment($this->tenant(), auth()->user(), ['name' => $this->deptName]); $this->message = 'Department created.'; $this->deptName = ''; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function createDesignation(HrService $service): void
    {
        try { $service->createDesignation($this->tenant(), auth()->user(), ['title' => $this->desigTitle, 'department_id' => $this->desigDeptId]); $this->message = 'Designation created.'; $this->desigTitle = ''; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function addComponentRow(): void { $this->components[] = ['kind' => 'earning', 'name' => '', 'calculation' => 'fixed', 'amount' => '']; }
    public function createStructure(HrService $service): void
    {
        try {
            $employee = Employee::where('tenant_id', $this->tenant()->id)->findOrFail($this->selectedId);
            $service->createSalaryStructure($employee, auth()->user(), ['effective_from' => $this->structFrom, 'effective_to' => $this->structTo, 'basic_salary' => (float) $this->basicSalary, 'components' => array_values(array_filter($this->components, fn ($c) => trim((string) ($c['name'] ?? '')) !== ''))]);
            $this->message = 'Salary structure created. It applies from '.$this->structFrom.'; earlier structures are preserved.';
            $this->reset(['basicSalary', 'structTo']);
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function uploadDocument(HrService $service): void
    {
        try {
            $employee = Employee::where('tenant_id', $this->tenant()->id)->findOrFail($this->selectedId);
            $contents = file_get_contents($this->docFile->getRealPath());
            $service->uploadDocument($employee, auth()->user(), $contents, $this->docFile->getClientOriginalName(), $this->docName ?? $this->docFile->getClientOriginalName());
            $this->message = 'Document uploaded to private storage.'; $this->reset(['docFile', 'docName']);
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(HrService $service)
    {
        $tenant = $this->tenant();
        $employees = $service->employeesQuery($tenant, auth()->user(), ['search' => $this->search, 'status' => $this->statusFilter])->paginate(15);
        $selected = $this->selectedId ? Employee::where('tenant_id', $tenant->id)->with(['documents', 'salaryStructures.components'])->find($this->selectedId) : null;
        return view('livewire.tenant.employee-manager', [
            'employees' => $employees, 'selected' => $selected,
            'branches' => Branch::where('tenant_id', $tenant->id)->orderBy('name')->get(),
            'departments' => Department::where('tenant_id', $tenant->id)->orderBy('name')->get(),
            'designations' => Designation::where('tenant_id', $tenant->id)->orderBy('title')->get(),
            'users' => User::where('tenant_id', $tenant->id)->orderBy('name')->get(),
        ]);
    }
}
