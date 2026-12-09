<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\SalaryComponent;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * HR master data: departments, designations, employees and documents,
 * salary structures (effective-dated, versioned, historically
 * preserved), attendance and leave. All operations are tenant-scoped
 * and branch-authorized; salary data access is permission-gated.
 *
 * Configurable HR rules live in tenant settings (see settings()):
 * working days, shift start, late threshold, lates-per-deduction-day
 * and the advance-recovery cap. No statutory rates or labour rules are
 * hardcoded anywhere in this module.
 */
final class HrService
{
    public function __construct(private EntitlementService $entitlements) {}

    // ------------------------------------------------------------------
    // Access & settings
    // ------------------------------------------------------------------

    public function requireHr(Tenant $tenant, User $actor): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'hr')) {
            throw ValidationException::withMessages(['module' => 'HR & Payroll is not included in your package. Please upgrade.']);
        }
    }

    public function requirePermission(User $actor, string $key): void
    {
        if ($actor->canManageTenant() || $actor->hasPermission($key)) {
            return;
        }
        throw new AuthorizationException('You do not have permission to perform this HR action.');
    }

    /** HR rules, with defaults. working_days uses PHP weekday numbers (0 = Sunday). */
    public function settings(Tenant $tenant): array
    {
        $values = TenantSetting::where('tenant_id', $tenant->id)->whereIn('key', [
            'hr.working_days', 'hr.shift_start', 'hr.late_threshold_minutes',
            'hr.lates_per_deduction_day', 'hr.advance_recovery_cap_percent',
        ])->pluck('value', 'key')->all();

        $workingDays = json_decode($values['hr.working_days'] ?? '[6,0,1,2,3,4]', true);
        if (! is_array($workingDays) || $workingDays === []) {
            $workingDays = [6, 0, 1, 2, 3, 4];
        }

        return [
            'working_days' => array_map('intval', $workingDays),
            'shift_start' => $values['hr.shift_start'] ?? '09:00',
            'late_threshold_minutes' => (int) ($values['hr.late_threshold_minutes'] ?? 15),
            'lates_per_deduction_day' => (int) ($values['hr.lates_per_deduction_day'] ?? 3),
            'advance_recovery_cap_percent' => (float) ($values['hr.advance_recovery_cap_percent'] ?? 100),
        ];
    }

    public function saveSettings(Tenant $tenant, User $actor, array $data): array
    {
        $this->requireHr($tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        $workingDays = array_values(array_unique(array_map('intval', $data['working_days'] ?? [])));
        if ($workingDays === []) {
            throw ValidationException::withMessages(['working_days' => 'Select at least one working day.']);
        }
        foreach ($workingDays as $day) {
            if ($day < 0 || $day > 6) {
                throw ValidationException::withMessages(['working_days' => 'Invalid working day.']);
            }
        }
        $cap = (float) ($data['advance_recovery_cap_percent'] ?? 100);
        if ($cap < 0 || $cap > 100) {
            throw ValidationException::withMessages(['advance_recovery_cap_percent' => 'Recovery cap must be between 0 and 100 percent.']);
        }
        $values = [
            'hr.working_days' => json_encode($workingDays),
            'hr.shift_start' => $data['shift_start'] ?? '09:00',
            'hr.late_threshold_minutes' => (string) max(0, (int) ($data['late_threshold_minutes'] ?? 15)),
            'hr.lates_per_deduction_day' => (string) max(0, (int) ($data['lates_per_deduction_day'] ?? 3)),
            'hr.advance_recovery_cap_percent' => (string) $cap,
        ];
        foreach ($values as $key => $value) {
            TenantSetting::updateOrCreate(['tenant_id' => $tenant->id, 'key' => $key], ['value' => $value]);
        }
        AuditService::log('hr.settings_updated', $tenant->id, $actor, Tenant::class, $tenant->id, null, $values);

        return $this->settings($tenant);
    }

    public function workingDaysInRange(Tenant $tenant, string $from, string $to): int
    {
        $working = $this->settings($tenant)['working_days'];
        $count = 0;
        $cursor = \Carbon\Carbon::parse($from);
        $end = \Carbon\Carbon::parse($to);
        while ($cursor->lte($end)) {
            if (in_array((int) $cursor->dayOfWeek, $working, true)) {
                $count++;
            }
            $cursor->addDay();
        }

        return $count;
    }

    // ------------------------------------------------------------------
    // Departments & designations
    // ------------------------------------------------------------------

    public function createDepartment(Tenant $tenant, User $actor, array $data): Department
    {
        $this->requireHr($tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Department name is required.']);
        }
        if (Department::where('tenant_id', $tenant->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'A department with this name already exists.']);
        }
        $department = Department::create(['tenant_id' => $tenant->id, 'name' => $name, 'description' => $data['description'] ?? null]);
        AuditService::log('hr.department_created', $tenant->id, $actor, Department::class, $department->id, null, ['name' => $name]);

        return $department;
    }

    public function deleteDepartment(Department $department, User $actor): void
    {
        $this->requireHr($department->tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        if ($department->employees()->exists()) {
            throw ValidationException::withMessages(['department' => 'This department still has employees. Reassign them first.']);
        }
        $department->delete();
        AuditService::log('hr.department_deleted', $department->tenant_id, $actor, Department::class, $department->id, null, ['name' => $department->name]);
    }

    public function createDesignation(Tenant $tenant, User $actor, array $data): Designation
    {
        $this->requireHr($tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'Designation title is required.']);
        }
        if (Designation::where('tenant_id', $tenant->id)->where('title', $title)->exists()) {
            throw ValidationException::withMessages(['title' => 'A designation with this title already exists.']);
        }
        $department = null;
        if (! empty($data['department_id'])) {
            $department = Department::where('tenant_id', $tenant->id)->findOrFail((int) $data['department_id']);
        }
        $designation = Designation::create(['tenant_id' => $tenant->id, 'department_id' => $department?->id, 'title' => $title]);
        AuditService::log('hr.designation_created', $tenant->id, $actor, Designation::class, $designation->id, null, ['title' => $title]);

        return $designation;
    }

    // ------------------------------------------------------------------
    // Employees
    // ------------------------------------------------------------------

    public function createEmployee(Tenant $tenant, User $actor, array $data): Employee
    {
        $this->requireHr($tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        BranchAccess::assertCanAccessBranch($actor, (int) ($data['branch_id'] ?? 0));
        $code = trim((string) ($data['employee_code'] ?? ''));
        $name = trim((string) ($data['name'] ?? ''));
        if ($code === '' || $name === '') {
            throw ValidationException::withMessages(['employee' => 'Employee code and name are required.']);
        }
        if (Employee::where('tenant_id', $tenant->id)->where('employee_code', $code)->exists()) {
            throw ValidationException::withMessages(['employee_code' => 'This employee code is already used.']);
        }
        $user = null;
        if (! empty($data['user_id'])) {
            $user = User::where('tenant_id', $tenant->id)->findOrFail((int) $data['user_id']);
            if (Employee::where('tenant_id', $tenant->id)->where('user_id', $user->id)->exists()) {
                throw ValidationException::withMessages(['user_id' => 'This user is already linked to an employee.']);
            }
        }
        $employee = Employee::create([
            'tenant_id' => $tenant->id, 'branch_id' => (int) $data['branch_id'],
            'department_id' => $data['department_id'] ?? null, 'designation_id' => $data['designation_id'] ?? null,
            'user_id' => $user?->id, 'employee_code' => $code, 'name' => $name,
            'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null,
            'joining_date' => $data['joining_date'], 'employment_type' => $data['employment_type'] ?? 'full_time',
            'status' => Employee::ACTIVE, 'address' => $data['address'] ?? null, 'notes' => $data['notes'] ?? null,
        ]);
        AuditService::log('hr.employee_created', $tenant->id, $actor, Employee::class, $employee->id, null, ['code' => $code, 'name' => $name]);

        return $employee;
    }

    public function updateEmployee(Employee $employee, User $actor, array $data): Employee
    {
        $this->requireHr($employee->tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        BranchAccess::assertCanAccessBranch($actor, $employee->branch_id);
        if (! empty($data['branch_id'])) {
            BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        }
        if (! empty($data['employee_code']) && $data['employee_code'] !== $employee->employee_code
            && Employee::where('tenant_id', $employee->tenant_id)->where('employee_code', $data['employee_code'])->exists()) {
            throw ValidationException::withMessages(['employee_code' => 'This employee code is already used.']);
        }
        $before = $employee->only(['branch_id', 'department_id', 'designation_id', 'name', 'phone', 'email', 'status']);
        $employee->update(array_intersect_key($data, array_flip(['branch_id', 'department_id', 'designation_id', 'user_id', 'employee_code', 'name', 'phone', 'email', 'joining_date', 'employment_type', 'address', 'notes'])));
        AuditService::log('hr.employee_updated', $employee->tenant_id, $actor, Employee::class, $employee->id, $before, $employee->fresh()->only(['branch_id', 'department_id', 'designation_id', 'name', 'phone', 'email', 'status']));

        return $employee->fresh();
    }

    public function setEmployeeStatus(Employee $employee, User $actor, string $status): Employee
    {
        $this->requireHr($employee->tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        BranchAccess::assertCanAccessBranch($actor, $employee->branch_id);
        if (! in_array($status, [Employee::ACTIVE, Employee::INACTIVE, Employee::TERMINATED], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid employee status.']);
        }
        $employee->update(['status' => $status]);
        AuditService::log('hr.employee_status_changed', $employee->tenant_id, $actor, Employee::class, $employee->id, null, ['status' => $status]);

        return $employee->fresh();
    }

    public function employeesQuery(Tenant $tenant, User $actor, array $filters = []): \Illuminate\Database\Eloquent\Builder
    {
        $this->requireHr($tenant, $actor);
        $this->requirePermission($actor, 'hr.view');
        $query = Employee::where('tenant_id', $tenant->id)->with(['branch', 'department', 'designation']);
        if (! $actor->canManageTenant()) {
            $ids = $actor->accessibleBranchIds();
            $query->whereIn('branch_id', $ids);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(fn ($q) => $q->where('name', 'like', $search)->orWhere('employee_code', 'like', $search));
        }

        return $query->orderBy('name');
    }

    // ------------------------------------------------------------------
    // Employee documents (private, tenant-isolated storage)
    // ------------------------------------------------------------------

    public function uploadDocument(Employee $employee, User $actor, string $contents, string $fileName, string $name): EmployeeDocument
    {
        $this->requireHr($employee->tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        BranchAccess::assertCanAccessBranch($actor, $employee->branch_id);
        // Upload guard (Phase 10 hardening): bound private-storage abuse.
        // No type allowlist here — HR documents legitimately include
        // contracts in varied formats; size is the enforced bound.
        if (strlen($contents) > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['document' => 'Document must not exceed 5 MB.']);
        }
        $path = 'hr-documents/'.$employee->tenant_id.'/'.$employee->id.'/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);
        Storage::disk('local')->put($path, $contents);
        $document = EmployeeDocument::create([
            'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id,
            'name' => $name, 'file_path' => $path, 'file_name' => $fileName, 'uploaded_by' => $actor->id,
        ]);
        AuditService::log('hr.document_uploaded', $employee->tenant_id, $actor, EmployeeDocument::class, $document->id, null, ['employee_id' => $employee->id, 'name' => $name]);

        return $document;
    }

    public function documentContents(EmployeeDocument $document, User $actor): string
    {
        $this->requireHr($document->tenant, $actor);
        // The employee themself may download their own documents; everyone
        // else needs hr.view and branch access.
        $isSelf = $document->employee->user_id !== null && $document->employee->user_id === $actor->id;
        if (! $isSelf) {
            $this->requirePermission($actor, 'hr.view');
            BranchAccess::assertCanAccessBranch($actor, $document->employee->branch_id);
        }
        if ($document->tenant_id !== $actor->tenant_id && ! $actor->isPlatformAdmin()) {
            throw new AuthorizationException('This document belongs to another business.');
        }

        return Storage::disk('local')->get($document->file_path);
    }

    // ------------------------------------------------------------------
    // Salary structures (effective-dated, historically preserved)
    // ------------------------------------------------------------------

    public function createSalaryStructure(Employee $employee, User $actor, array $data): SalaryStructure
    {
        $this->requireHr($employee->tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        BranchAccess::assertCanAccessBranch($actor, $employee->branch_id);
        $from = $data['effective_from'];
        $to = $data['effective_to'] ?? null;
        if ($to !== null && $to < $from) {
            throw ValidationException::withMessages(['effective_to' => 'Effective-to must be on or after effective-from.']);
        }
        if ((float) ($data['basic_salary'] ?? 0) < 0) {
            throw ValidationException::withMessages(['basic_salary' => 'Basic salary cannot be negative.']);
        }

        return DB::transaction(function () use ($employee, $actor, $data, $from, $to): SalaryStructure {
            $existing = SalaryStructure::where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)->orderBy('effective_from')->get();
            foreach ($existing as $other) {
                $otherTo = $other->effective_to?->toDateString();
                // Supersede an open-ended structure that started earlier.
                if ($otherTo === null && $other->effective_from->toDateString() < $from) {
                    continue;
                }
                if ($other->effective_from->toDateString() <= ($to ?? '9999-12-31') && ($otherTo ?? '9999-12-31') >= $from) {
                    throw ValidationException::withMessages(['effective_from' => 'This effective period overlaps an existing salary structure for this employee. Create the new structure from a later date.']);
                }
            }
            // Close the previously open structure the day before the new one starts.
            $open = $existing->first(fn ($s) => $s->effective_to === null && $s->effective_from->toDateString() < $from);
            if ($open) {
                $open->update(['effective_to' => \Carbon\Carbon::parse($from)->subDay()->toDateString()]);
            }
            $structure = SalaryStructure::create([
                'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id,
                'effective_from' => $from, 'effective_to' => $to,
                'basic_salary' => (float) $data['basic_salary'], 'notes' => $data['notes'] ?? null, 'created_by' => $actor->id,
            ]);
            $this->syncComponents($structure, $data['components'] ?? []);
            AuditService::log('hr.salary_structure_created', $employee->tenant_id, $actor, SalaryStructure::class, $structure->id, null, ['employee_id' => $employee->id, 'effective_from' => $from]);

            return $structure;
        });
    }

    private function syncComponents(SalaryStructure $structure, array $components): void
    {
        $rows = [];
        foreach ($components as $i => $component) {
            $kind = $component['kind'] ?? '';
            $calculation = $component['calculation'] ?? SalaryComponent::FIXED;
            if (! in_array($kind, [SalaryComponent::EARNING, SalaryComponent::DEDUCTION], true)
                || ! in_array($calculation, [SalaryComponent::FIXED, SalaryComponent::PERCENT_OF_BASIC], true)
                || trim((string) ($component['name'] ?? '')) === '' || (float) ($component['amount'] ?? 0) < 0) {
                throw ValidationException::withMessages(['components' => 'Each salary component needs a kind, a name and a non-negative amount.']);
            }
            $rows[] = [
                'tenant_id' => $structure->tenant_id, 'salary_structure_id' => $structure->id,
                'kind' => $kind, 'name' => trim((string) $component['name']),
                'calculation' => $calculation, 'amount' => (float) $component['amount'], 'sort_order' => $i,
            ];
        }
        $structure->components()->delete();
        if ($rows !== []) {
            SalaryComponent::insert($rows);
        }
    }

    /** A structure referenced by any payroll item is historical and can never be edited. Create a new version instead. */
    public function updateSalaryStructure(SalaryStructure $structure, User $actor, array $data): SalaryStructure
    {
        $this->requireHr($structure->tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        if ($structure->payrollItems()->exists()) {
            throw ValidationException::withMessages(['structure' => 'This salary structure is already used in a payroll run and is preserved for history. Create a new structure with a later effective date.']);
        }

        return DB::transaction(function () use ($structure, $actor, $data): SalaryStructure {
            $structure->update(array_intersect_key($data, array_flip(['basic_salary', 'notes'])));
            if (array_key_exists('components', $data)) {
                $this->syncComponents($structure, $data['components']);
            }
            AuditService::log('hr.salary_structure_updated', $structure->tenant_id, $actor, SalaryStructure::class, $structure->id, null, ['employee_id' => $structure->employee_id]);

            return $structure->fresh();
        });
    }

    public function structureForDate(Employee $employee, string $date): ?SalaryStructure
    {
        return SalaryStructure::where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->where('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->with('components')->first();
    }

    // ------------------------------------------------------------------
    // Attendance
    // ------------------------------------------------------------------

    public function recordAttendance(Employee $employee, User $actor, array $data): AttendanceRecord
    {
        $this->requireHr($employee->tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        BranchAccess::assertCanAccessBranch($actor, $employee->branch_id);
        $date = $data['work_date'];
        if ($date > now()->toDateString()) {
            throw ValidationException::withMessages(['work_date' => 'Attendance cannot be recorded for a future date.']);
        }
        if (AttendanceRecord::where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)->whereDate('work_date', $date)->exists()) {
            throw ValidationException::withMessages(['work_date' => 'Attendance for this employee and date already exists. Edit it instead.']);
        }
        $status = $data['status'] ?? AttendanceRecord::PRESENT;
        if (! in_array($status, AttendanceRecord::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Invalid attendance status.']);
        }
        $minutesLate = $this->minutesLate($employee->tenant, $data['check_in'] ?? null);
        if (! empty($data['check_in']) && $minutesLate > 0 && $status === AttendanceRecord::PRESENT) {
            $status = AttendanceRecord::LATE;
        }
        $record = AttendanceRecord::create([
            'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id, 'branch_id' => $employee->branch_id,
            'work_date' => $date, 'status' => $status, 'check_in' => $data['check_in'] ?? null,
            'check_out' => $data['check_out'] ?? null, 'minutes_late' => $minutesLate,
            'notes' => $data['notes'] ?? null, 'recorded_by' => $actor->id,
        ]);
        AuditService::log('hr.attendance_recorded', $employee->tenant_id, $actor, AttendanceRecord::class, $record->id, null, ['employee_id' => $employee->id, 'work_date' => $date, 'status' => $status]);

        return $record;
    }

    private function minutesLate(Tenant $tenant, ?string $checkIn): int
    {
        if (! $checkIn) {
            return 0;
        }
        $start = \Carbon\Carbon::parse($this->settings($tenant)['shift_start']);
        $in = \Carbon\Carbon::parse($checkIn);

        return $in->greaterThan($start) ? (int) $start->diffInMinutes($in) : 0;
    }

    public function attendanceSummary(Employee $employee, string $from, string $to): array
    {
        $settings = $this->settings($employee->tenant);
        $records = AttendanceRecord::where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->whereBetween('work_date', [$from, $to])->get();
        $counts = array_fill_keys(AttendanceRecord::STATUSES, 0);
        $countableLates = 0;
        foreach ($records as $record) {
            $counts[$record->status]++;
            if ($record->status === AttendanceRecord::LATE && $record->minutes_late > $settings['late_threshold_minutes']) {
                $countableLates++;
            }
        }

        return [
            'working_days' => $this->workingDaysInRange($employee->tenant, $from, $to),
            'counts' => $counts,
            'countable_lates' => $countableLates,
            'recorded_days' => $records->count(),
        ];
    }

    // ------------------------------------------------------------------
    // Leave
    // ------------------------------------------------------------------

    public function createLeaveType(Tenant $tenant, User $actor, array $data): LeaveType
    {
        $this->requireHr($tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || (int) ($data['days_per_year'] ?? -1) < 0) {
            throw ValidationException::withMessages(['leave_type' => 'Leave type needs a name and a non-negative yearly allowance.']);
        }
        if (LeaveType::where('tenant_id', $tenant->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'A leave type with this name already exists.']);
        }
        $type = LeaveType::create(['tenant_id' => $tenant->id, 'name' => $name, 'days_per_year' => (int) $data['days_per_year'], 'is_paid' => (bool) ($data['is_paid'] ?? true)]);
        AuditService::log('hr.leave_type_created', $tenant->id, $actor, LeaveType::class, $type->id, null, ['name' => $name]);

        return $type;
    }

    public function requestLeave(Employee $employee, User $actor, array $data): LeaveRequest
    {
        $this->requireHr($employee->tenant, $actor);
        // Employees request their own leave; managers need hr.manage.
        $isSelf = $employee->user_id !== null && $employee->user_id === $actor->id;
        if (! $isSelf) {
            $this->requirePermission($actor, 'hr.manage');
        }
        BranchAccess::assertCanAccessBranch($actor, $employee->branch_id);
        $type = LeaveType::where('tenant_id', $employee->tenant_id)->findOrFail((int) $data['leave_type_id']);
        $start = $data['start_date'];
        $end = $data['end_date'];
        if ($end < $start) {
            throw ValidationException::withMessages(['end_date' => 'Leave end date must be on or after the start date.']);
        }
        $overlap = LeaveRequest::where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->whereIn('status', [LeaveRequest::PENDING, LeaveRequest::APPROVED])
            ->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['dates' => 'This leave overlaps an existing pending or approved request.']);
        }
        $days = \Carbon\Carbon::parse($start)->diffInDays(\Carbon\Carbon::parse($end)) + 1;
        $request = LeaveRequest::create([
            'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id,
            'start_date' => $start, 'end_date' => $end, 'total_days' => $days,
            'status' => LeaveRequest::PENDING, 'reason' => $data['reason'] ?? null,
        ]);
        AuditService::log('hr.leave_requested', $employee->tenant_id, $actor, LeaveRequest::class, $request->id, null, ['employee_id' => $employee->id, 'days' => $days]);

        return $request;
    }

    public function reviewLeave(LeaveRequest $request, User $actor, string $status): LeaveRequest
    {
        $this->requireHr($request->tenant, $actor);
        $this->requirePermission($actor, 'hr.manage');
        if ($request->status !== LeaveRequest::PENDING) {
            throw ValidationException::withMessages(['status' => 'Only pending leave requests can be reviewed.']);
        }
        if (! in_array($status, [LeaveRequest::APPROVED, LeaveRequest::REJECTED], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid review decision.']);
        }
        if ($status === LeaveRequest::APPROVED && $request->leaveType->is_paid) {
            $balance = $this->leaveBalance($request->employee, $request->leaveType, (int) $request->start_date->format('Y'));
            if ((float) $request->total_days > $balance + 0.005) {
                throw ValidationException::withMessages(['balance' => 'This employee has only '.number_format($balance, 2).' paid leave days left for this type this year.']);
            }
        }
        $request->update(['status' => $status, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
        AuditService::log('hr.leave_reviewed', $request->tenant_id, $actor, LeaveRequest::class, $request->id, null, ['status' => $status]);

        return $request->fresh();
    }

    /** Remaining paid-leave days for a type in a calendar year (approved requests only). */
    public function leaveBalance(Employee $employee, LeaveType $type, int $year): float
    {
        $used = (float) LeaveRequest::where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)->where('status', LeaveRequest::APPROVED)
            ->whereYear('start_date', $year)->sum('total_days');

        return max(0, $type->days_per_year - $used);
    }

    /** Working days of approved leave inside a period, split paid/unpaid. */
    public function leaveDaysInPeriod(Employee $employee, string $from, string $to): array
    {
        $settings = $this->settings($employee->tenant);
        $paid = 0;
        $unpaid = 0;
        $requests = LeaveRequest::where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->where('status', LeaveRequest::APPROVED)->where('start_date', '<=', $to)->where('end_date', '>=', $from)
            ->with('leaveType')->get();
        foreach ($requests as $request) {
            $cursor = \Carbon\Carbon::parse(max($from, $request->start_date->toDateString()));
            $end = \Carbon\Carbon::parse(min($to, $request->end_date->toDateString()));
            while ($cursor->lte($end)) {
                if (in_array((int) $cursor->dayOfWeek, $settings['working_days'], true)) {
                    if ($request->leaveType->is_paid) {
                        $paid++;
                    } else {
                        $unpaid++;
                    }
                }
                $cursor->addDay();
            }
        }

        return ['paid' => $paid, 'unpaid' => $unpaid];
    }
}
