<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\CashBankAccount;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\SalaryAdvance;
use App\Models\SalaryStructure;
use App\Models\Tenant;
use App\Models\TenantEntitlement;
use App\Models\User;
use App\Models\UserBranchAssignment;
use App\Services\HrService;
use App\Services\PayrollService;
use App\Services\TenantService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class HrPayrollTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenant(string $plan = 'professional'): array
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $suffix = substr(uniqid(), -6);
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner-'.$suffix.'@acme.test',
            'password' => 'password123', 'business_name' => 'Acme Traders '.$suffix,
            'industry_slug' => 'general_retail', 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->firstOrFail();

        return [$tenant, $owner, $branch];
    }

    private function makeEmployee(Tenant $tenant, User $owner, Branch $branch, string $code = 'EMP-001', string $name = 'Rahim Uddin'): Employee
    {
        return app(HrService::class)->createEmployee($tenant, $owner, [
            'branch_id' => $branch->id, 'employee_code' => $code, 'name' => $name,
            'phone' => '01700000000', 'joining_date' => '2026-01-01',
        ]);
    }

    private function makeStructure(Employee $employee, User $owner, string $from = '2026-01-01', string $basic = '30000.00', array $components = []): SalaryStructure
    {
        return app(HrService::class)->createSalaryStructure($employee, $owner, [
            'effective_from' => $from, 'basic_salary' => $basic,
            'components' => $components ?: [
                ['kind' => 'earning', 'name' => 'House rent', 'calculation' => 'percent_of_basic', 'amount' => 40],
                ['kind' => 'deduction', 'name' => 'Provident fund', 'calculation' => 'fixed', 'amount' => 1000],
            ],
        ]);
    }

    private function cashAccount(Tenant $tenant, string $name = 'Cash in Hand'): CashBankAccount
    {
        return CashBankAccount::where('tenant_id', $tenant->id)->where('name', $name)->firstOrFail();
    }

    private function journalLines(JournalEntry $entry): array
    {
        return $entry->lines()->with('account')->get()->map(fn ($l) => [$l->account->code, $l->debit, $l->credit])->all();
    }

    private function lineFor(array $lines, string $code): ?array
    {
        foreach ($lines as $line) {
            if ($line[0] === $code) {
                return $line;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Employees, departments, documents
    // ------------------------------------------------------------------

    public function test_employee_creation_enforces_unique_code_and_tenant_isolation(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        [$tenant2] = $this->setupTenant();
        $hr = app(HrService::class);

        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->assertSame('EMP-001', $employee->employee_code);

        try {
            $this->makeEmployee($tenant, $owner, $branch);
            $this->fail('Duplicate employee code must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('employee_code', $e->errors());
        }

        $otherTenantEmployees = $hr->employeesQuery($tenant2, $tenant2->users()->first(), [])->get();
        $this->assertFalse($otherTenantEmployees->contains('id', $employee->id));
    }

    public function test_department_cannot_be_deleted_while_it_has_employees(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $hr = app(HrService::class);
        $dept = $hr->createDepartment($tenant, $owner, ['name' => 'Sales']);
        $this->makeEmployee($tenant, $owner, $branch);
        Employee::where('tenant_id', $tenant->id)->first()->update(['department_id' => $dept->id]);

        try {
            $hr->deleteDepartment($dept, $owner);
            $this->fail('Department with employees must not be deletable.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertTrue(Department::where('id', $dept->id)->exists());
        }
    }

    public function test_employee_document_uses_private_tenant_storage(): void
    {
        Storage::fake('local');
        [$tenant, $owner, $branch] = $this->setupTenant();
        [$tenant2, $owner2] = $this->setupTenant();
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $doc = app(HrService::class)->uploadDocument($employee, $owner, 'contract-bytes', 'contract.pdf', 'Contract');

        $this->assertStringStartsWith('hr-documents/'.$tenant->id.'/', $doc->file_path);
        Storage::disk('local')->assertExists($doc->file_path);
        $this->assertSame('contract-bytes', app(HrService::class)->documentContents($doc, $owner));

        // Cross-tenant download over HTTP is a 404, never a leak.
        $this->actingAs($owner2)->get(route('app.hr.document', $doc))->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Salary structures: effective dates + history
    // ------------------------------------------------------------------

    public function test_salary_structure_versioning_closes_previous_structure_and_rejects_overlap(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $hr = app(HrService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);

        $first = $this->makeStructure($employee, $owner, '2026-01-01', '30000.00');
        $second = $this->makeStructure($employee, $owner, '2026-11-01', '35000.00');

        $this->assertSame('2026-10-31', $first->fresh()->effective_to->toDateString());
        $this->assertSame('35000.00', $hr->structureForDate($employee, '2026-11-15')->basic_salary);
        $this->assertSame('30000.00', $hr->structureForDate($employee, '2026-06-15')->basic_salary);

        try {
            $this->makeStructure($employee, $owner, '2026-06-01', '40000.00');
            $this->fail('Overlapping structure must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('effective_from', $e->errors());
        }
        $this->assertSame($second->id, $hr->structureForDate($employee, '2026-11-15')->id);
    }

    // ------------------------------------------------------------------
    // Attendance & leave
    // ------------------------------------------------------------------

    public function test_attendance_rejects_duplicates_and_computes_late_minutes(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $hr = app(HrService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);

        $record = $hr->recordAttendance($employee, $owner, ['work_date' => '2026-11-02', 'check_in' => '09:30', 'check_out' => '18:00']);
        $this->assertSame('late', $record->status);
        $this->assertSame(30, $record->minutes_late);

        try {
            $hr->recordAttendance($employee, $owner, ['work_date' => '2026-11-02', 'status' => 'present']);
            $this->fail('Duplicate attendance day must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('work_date', $e->errors());
        }

        try {
            $hr->recordAttendance($employee, $owner, ['work_date' => now()->addDay()->toDateString(), 'status' => 'present']);
            $this->fail('Future attendance must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('work_date', $e->errors());
        }
    }

    public function test_leave_overlap_and_balance_enforcement(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $hr = app(HrService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $type = $hr->createLeaveType($tenant, $owner, ['name' => 'Annual', 'days_per_year' => 10, 'is_paid' => true]);

        $first = $hr->requestLeave($employee, $owner, ['leave_type_id' => $type->id, 'start_date' => '2026-11-02', 'end_date' => '2026-11-04', 'reason' => 'Family']);
        $this->assertSame(3.0, (float) $first->total_days);

        try {
            $hr->requestLeave($employee, $owner, ['leave_type_id' => $type->id, 'start_date' => '2026-11-04', 'end_date' => '2026-11-05']);
            $this->fail('Overlapping leave must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('dates', $e->errors());
        }

        $hr->reviewLeave($first, $owner, 'approved');
        $this->assertSame(7.0, $hr->leaveBalance($employee, $type, 2026));

        $tooBig = $hr->requestLeave($employee, $owner, ['leave_type_id' => $type->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-10']);
        try {
            $hr->reviewLeave($tooBig, $owner, 'approved');
            $this->fail('Approval beyond balance must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('balance', $e->errors());
        }
        $this->assertSame('pending', $tooBig->fresh()->status);
    }

    public function test_hr_settings_validation_and_working_days(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $hr = app(HrService::class);

        try {
            $hr->saveSettings($tenant, $owner, ['working_days' => []]);
            $this->fail('Empty working days must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('working_days', $e->errors());
        }

        // November 2026 has 26 Sat–Thu working days (4 Fridays).
        $this->assertSame(26, $hr->workingDaysInRange($tenant, '2026-11-01', '2026-11-30'));
        $hr->saveSettings($tenant, $owner, ['working_days' => [5], 'shift_start' => '09:00', 'late_threshold_minutes' => 15, 'lates_per_deduction_day' => 3, 'advance_recovery_cap_percent' => 100]);
        $this->assertSame(4, $hr->workingDaysInRange($tenant, '2026-11-01', '2026-11-30'));
    }

    // ------------------------------------------------------------------
    // Payroll generation & snapshots
    // ------------------------------------------------------------------

    public function test_payroll_generation_snapshots_earnings_and_deductions(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);

        $result = app(PayrollService::class)->generateRun($tenant, $owner, ['month' => '2026-11']);
        $run = $result['run'];
        $item = $run->items()->firstOrFail();

        // Gross: 30000 basic + 40% house rent (12000) = 42000; deduction 1000.
        $this->assertSame('42000.00', $item->gross_pay);
        $this->assertSame('1000.00', $item->deductions_total);
        $this->assertSame('41000.00', $item->net_pay);
        $this->assertSame('30000.00', $item->snapshot['structure']['basic_salary']);
        $this->assertSame(26, $item->snapshot['attendance']['working_days']);
        $this->assertSame('42000.00', collect($item->snapshot['earnings'])->sum(fn ($e) => (float) $e['amount']) ? number_format(collect($item->snapshot['earnings'])->sum(fn ($e) => (float) $e['amount']), 2, '.', '') : '0.00');

        // Duplicate run for the same month is rejected.
        try {
            app(PayrollService::class)->generateRun($tenant, $owner, ['month' => '2026-11']);
            $this->fail('Duplicate monthly run must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('month', $e->errors());
        }
    }

    public function test_absence_and_late_deductions_follow_configured_rules(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $hr = app(HrService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);

        // 2 absent days + 3 countable lates (3 lates = 1 deduction day).
        $hr->recordAttendance($employee, $owner, ['work_date' => '2026-11-02', 'status' => 'absent']);
        $hr->recordAttendance($employee, $owner, ['work_date' => '2026-11-03', 'status' => 'absent']);
        foreach (['2026-11-04', '2026-11-05', '2026-11-08'] as $day) {
            $hr->recordAttendance($employee, $owner, ['work_date' => $day, 'check_in' => '09:30']);
        }

        $result = app(PayrollService::class)->generateRun($tenant, $owner, ['month' => '2026-11']);
        $item = $result['run']->items()->firstOrFail();

        // Daily rate 42000 / 26 = 1615.3846. Deductions: 1000 + 3230.77 + 1615.38 = 5846.15.
        $this->assertSame('5846.15', $item->deductions_total);
        $this->assertSame('36153.85', $item->net_pay);
        $this->assertSame(3, $item->snapshot['attendance']['countable_lates']);
    }

    public function test_unpaid_leave_deducts_and_paid_leave_does_not(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $hr = app(HrService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);
        $paid = $hr->createLeaveType($tenant, $owner, ['name' => 'Annual', 'days_per_year' => 20, 'is_paid' => true]);
        $unpaid = $hr->createLeaveType($tenant, $owner, ['name' => 'Unpaid', 'days_per_year' => 30, 'is_paid' => false]);
        $r1 = $hr->requestLeave($employee, $owner, ['leave_type_id' => $paid->id, 'start_date' => '2026-11-02', 'end_date' => '2026-11-02']);
        $hr->reviewLeave($r1, $owner, 'approved');
        $r2 = $hr->requestLeave($employee, $owner, ['leave_type_id' => $unpaid->id, 'start_date' => '2026-11-03', 'end_date' => '2026-11-03']);
        $hr->reviewLeave($r2, $owner, 'approved');

        $result = app(PayrollService::class)->generateRun($tenant, $owner, ['month' => '2026-11']);
        $item = $result['run']->items()->firstOrFail();

        $this->assertSame(['paid' => 1, 'unpaid' => 1], $item->snapshot['leave']);
        // Deductions: 1000 component + 1 unpaid day at 1615.38 = 2615.38.
        $this->assertSame('2615.38', $item->deductions_total);
    }

    public function test_generated_run_snapshot_survives_later_structure_change(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $hr = app(HrService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner, '2026-01-01', '30000.00');
        $result = app(PayrollService::class)->generateRun($tenant, $owner, ['month' => '2026-11']);
        $item = $result['run']->items()->firstOrFail();

        // New structure from December; the November snapshot must not move.
        $this->makeStructure($employee, $owner, '2026-12-01', '50000.00');
        $this->assertSame('41000.00', $item->fresh()->net_pay);
        $this->assertSame('30000.00', $item->fresh()->snapshot['structure']['basic_salary']);

        // And the used structure can never be edited.
        try {
            $hr->updateSalaryStructure(SalaryStructure::where('employee_id', $employee->id)->orderBy('effective_from')->first(), $owner, ['basic_salary' => 1]);
            $this->fail('Editing a structure used in a payroll run must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('structure', $e->errors());
        }
    }

    public function test_employee_without_structure_is_skipped_and_reported(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $this->makeEmployee($tenant, $owner, $branch, 'EMP-001', 'No Structure');
        $with = $this->makeEmployee($tenant, $owner, $branch, 'EMP-002', 'Has Structure');
        $this->makeStructure($with, $owner);

        $result = app(PayrollService::class)->generateRun($tenant, $owner, ['month' => '2026-11']);
        $this->assertCount(1, $result['run']->items);
        $this->assertCount(1, $result['skipped']);
        $this->assertStringContainsString('No Structure', $result['skipped'][0]);
    }

    // ------------------------------------------------------------------
    // Advances + accounting integration
    // ------------------------------------------------------------------

    public function test_salary_advance_posts_employee_advances_journal_and_recovers_through_payroll(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $payroll = app(PayrollService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);
        $cash = $this->cashAccount($tenant);

        $advance = $payroll->createAdvance($employee, $owner, ['amount' => 5000, 'advance_date' => '2026-11-05', 'cash_bank_account_id' => $cash->id]);
        $payroll->approveAdvance($advance, $owner);
        $advance = $payroll->payAdvance($advance, $owner, []);

        $this->assertSame(SalaryAdvance::PAID, $advance->status);
        $journal = JournalEntry::findOrFail($advance->journal_entry_id);
        $lines = $this->journalLines($journal);
        $this->assertSame('5000.00', $this->lineFor($lines, '1070')[1]);
        $this->assertSame($journal->totalDebit(), $journal->totalCredit());

        // Payroll recovers the full advance (cap 100%).
        $result = $payroll->generateRun($tenant, $owner, ['month' => '2026-11']);
        $item = $result['run']->items()->firstOrFail();
        $this->assertSame('5000.00', $item->advance_recovery);
        $this->assertSame('36000.00', $item->net_pay);

        $run = $payroll->approveRun($result['run'], $owner);
        $approvalLines = $this->journalLines(JournalEntry::findOrFail($run->journal_entry_id));
        // Dr Salary Expense 41000 (42000 − 1000 deductions) / Cr Salary Payable 41000 (36000 net + 5000 recovery).
        $this->assertSame('41000.00', $this->lineFor($approvalLines, '5030')[1]);
        $this->assertSame('41000.00', $this->lineFor($approvalLines, '2070')[2]);

        $run = $payroll->payRun($run, $owner, ['payment_method' => 'cash', 'cash_bank_account_id' => $cash->id]);
        $paymentLines = $this->journalLines(JournalEntry::findOrFail($run->payment_journal_entry_id));
        $this->assertSame('41000.00', $this->lineFor($paymentLines, '2070')[1]);
        $this->assertSame('5000.00', $this->lineFor($paymentLines, '1070')[2]);
        $this->assertSame(SalaryAdvance::RECOVERED, $advance->fresh()->status);
        $this->assertSame('0.00', $payroll->outstandingAdvances($employee));

        // Paying/approving again is idempotent: no second journal.
        $before = JournalEntry::where('tenant_id', $tenant->id)->count();
        $payroll->approveRun($run, $owner);
        $payroll->payRun($run, $owner, ['payment_method' => 'cash', 'cash_bank_account_id' => $cash->id]);
        $this->assertSame($before, JournalEntry::where('tenant_id', $tenant->id)->count());
    }

    public function test_partial_advance_recovery_respects_cap(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $hr = app(HrService::class);
        $payroll = app(PayrollService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);
        $cash = $this->cashAccount($tenant);
        $hr->saveSettings($tenant, $owner, ['working_days' => [6, 0, 1, 2, 3, 4], 'shift_start' => '09:00', 'late_threshold_minutes' => 15, 'lates_per_deduction_day' => 3, 'advance_recovery_cap_percent' => 50]);

        $advance = $payroll->createAdvance($employee, $owner, ['amount' => 30000, 'cash_bank_account_id' => $cash->id]);
        $payroll->approveAdvance($advance, $owner);
        $payroll->payAdvance($advance, $owner, []);

        $result = $payroll->generateRun($tenant, $owner, ['month' => '2026-11']);
        $item = $result['run']->items()->firstOrFail();
        // Net before recovery 41000; cap 50% → 20500 recovered.
        $this->assertSame('20500.00', $item->advance_recovery);
        $this->assertSame('20500.00', $item->net_pay);

        $run = $payroll->approveRun($result['run'], $owner);
        $payroll->payRun($run, $owner, ['payment_method' => 'cash', 'cash_bank_account_id' => $cash->id]);
        $this->assertSame(SalaryAdvance::PARTIALLY_RECOVERED, $advance->fresh()->status);
        $this->assertSame('9500.00', $advance->fresh()->outstanding());
    }

    public function test_approved_and_paid_runs_are_immutable(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $payroll = app(PayrollService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);
        $result = $payroll->generateRun($tenant, $owner, ['month' => '2026-11']);
        $run = $payroll->approveRun($result['run'], $owner);

        foreach ([
            fn () => $payroll->regenerateDraftRun($run, $owner),
            fn () => $payroll->deleteDraftRun($run, $owner),
        ] as $action) {
            try {
                $action();
                $this->fail('Approved runs must be immutable.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('run', $e->errors());
            }
        }
        $this->assertSame('41000.00', $run->fresh()->total_net);
    }

    public function test_supplementary_run_corrects_overpayment_without_editing_original(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $payroll = app(PayrollService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);
        $result = $payroll->generateRun($tenant, $owner, ['month' => '2026-11']);
        $run = $payroll->approveRun($result['run'], $owner);
        $cash = $this->cashAccount($tenant);
        $payroll->payRun($run, $owner, ['payment_method' => 'cash', 'cash_bank_account_id' => $cash->id]);

        $supp = $payroll->createSupplementaryRun($tenant, $owner, [
            'month' => '2026-12', 'corrects_run_id' => $run->id,
            'items' => [['employee_id' => $employee->id, 'earnings' => [], 'deductions' => [['name' => 'Overpayment recovery', 'amount' => 1000]], 'notes' => 'November overpaid by 1000']],
        ]);
        $this->assertTrue($supp->is_supplementary);
        $this->assertSame('-1000.00', $supp->items()->firstOrFail()->net_pay);

        $supp = $payroll->approveRun($supp, $owner);
        $lines = $this->journalLines(JournalEntry::findOrFail($supp->journal_entry_id));
        // Expense −1000 → Cr Salary Expense; payable −1000 → Dr Salary Payable.
        $this->assertSame('1000.00', $this->lineFor($lines, '5030')[2]);
        $this->assertSame('1000.00', $this->lineFor($lines, '2070')[1]);

        $supp = $payroll->payRun($supp, $owner, ['payment_method' => 'cash', 'cash_bank_account_id' => $cash->id]);
        $payLines = $this->journalLines(JournalEntry::findOrFail($supp->payment_journal_entry_id));
        $this->assertSame('1000.00', $this->lineFor($payLines, '2070')[2]);
        $this->assertSame('41000.00', $run->fresh()->total_net);
    }

    public function test_accounting_disabled_tenant_posts_no_payroll_journals(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        TenantEntitlement::where('tenant_id', $tenant->id)->where('module_key', 'accounting')->update(['enabled' => false]);
        $payroll = app(PayrollService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);

        $result = $payroll->generateRun($tenant, $owner, ['month' => '2026-11']);
        $run = $payroll->approveRun($result['run'], $owner);
        $this->assertNull($run->journal_entry_id);
        $run = $payroll->payRun($run, $owner, ['payment_method' => 'cash', 'cash_bank_account_id' => $this->cashAccount($tenant)->id]);
        $this->assertSame(PayrollRun::PAID, $run->status);
        $this->assertSame(0, JournalEntry::where('tenant_id', $tenant->id)->count());
    }

    // ------------------------------------------------------------------
    // Branch scoping, payslip access, entitlements, pages
    // ------------------------------------------------------------------

    public function test_branch_scoped_staff_cannot_generate_for_other_branches(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $branch2 = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Chattogram', 'code' => 'CTG', 'is_main' => false]);
        $staff = User::create([
            'tenant_id' => $tenant->id, 'name' => 'Staff', 'email' => 'staff-'.uniqid().'@acme.test',
            'password' => bcrypt('password123'), 'role' => 'staff', 'email_verified_at' => now(),
        ]);
        UserBranchAssignment::create(['user_id' => $staff->id, 'branch_id' => $branch->id, 'tenant_id' => $tenant->id]);

        // Staff can generate for their own branch only.
        try {
            app(PayrollService::class)->generateRun($tenant, $staff, ['month' => '2026-11', 'branch_id' => $branch2->id]);
            $this->fail('Branch-scoped staff must not generate payroll for another branch.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_payslip_access_is_strict(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        [$tenant2, $owner2] = $this->setupTenant();
        $payroll = app(PayrollService::class);
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $other = $this->makeEmployee($tenant, $owner, $branch, 'EMP-002', 'Other Employee');
        $this->makeStructure($employee, $owner);
        $this->makeStructure($other, $owner);
        $result = $payroll->generateRun($tenant, $owner, ['month' => '2026-11']);
        $item = $result['run']->items()->where('employee_id', $employee->id)->firstOrFail();

        // Owner can view.
        TenantContext::forget();
        $this->actingAs($owner)->get(route('app.hr.payslip', $item))->assertOk();
        // Another tenant gets 404.
        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.hr.payslip', $item))->assertNotFound();

        // Linked employee views only their own payslip. TenantContext is
        // a process-static, so forget it between users from different
        // tenants or route-model binding is scoped to the stale tenant.
        $linked = User::create(['tenant_id' => $tenant->id, 'name' => 'Rahim', 'email' => 'rahim-'.uniqid().'@acme.test', 'password' => bcrypt('password123'), 'role' => 'staff']);
        $linked->forceFill(['email_verified_at' => now()])->save();
        $employee->update(['user_id' => $linked->id]);
        TenantContext::forget();
        $this->actingAs($linked)->get(route('app.hr.payslip', $item))->assertOk();

        $otherItem = $result['run']->items()->where('employee_id', $other->id)->firstOrFail();
        TenantContext::forget();
        $this->actingAs($linked)->get(route('app.hr.payslip', $otherItem))->assertForbidden();

        // Unlinked staff with no HR permissions is denied.
        $staff = User::create(['tenant_id' => $tenant->id, 'name' => 'NoPerm', 'email' => 'noperm-'.uniqid().'@acme.test', 'password' => bcrypt('password123'), 'role' => 'staff']);
        $staff->forceFill(['email_verified_at' => now()])->save();
        TenantContext::forget();
        $this->actingAs($staff)->get(route('app.hr.payslip', $item))->assertForbidden();
    }

    public function test_basic_tenant_is_blocked_from_hr_pages_and_professional_can_load_them(): void
    {
        [$tenant, $owner] = $this->setupTenant('basic');
        [$tenant2, $owner2] = $this->setupTenant('professional');
        TenantContext::forget();
        $this->actingAs($owner)->get(route('app.hr.payroll'))->assertForbidden();
        TenantContext::forget();
        $this->actingAs($owner)->get(route('app.hr'))->assertForbidden();

        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.hr'))->assertOk();
        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.hr.payroll'))->assertOk();
        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.hr.employees'))->assertOk();
        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.hr.advances'))->assertOk();
        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.hr.attendance'))->assertOk();
        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.hr.leave'))->assertOk();
        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.hr.settings'))->assertOk();
    }

    public function test_payroll_manager_generates_and_approves_through_livewire(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $employee = $this->makeEmployee($tenant, $owner, $branch);
        $this->makeStructure($employee, $owner);

        Livewire::actingAs($owner)->test(\App\Livewire\Tenant\PayrollManager::class)
            ->set('month', '2026-11')
            ->call('generate')
            ->assertSee('Payroll run generated')
            ->call('approve')
            ->assertSee('Payroll approved');

        $this->assertSame(PayrollRun::APPROVED, PayrollRun::where('tenant_id', $tenant->id)->first()->status);
    }

    public function test_future_month_payroll_is_rejected(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        try {
            app(PayrollService::class)->generateRun($tenant, $owner, ['month' => now()->addMonth()->format('Y-m')]);
            $this->fail('Future month payroll must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('month', $e->errors());
        }
    }
}
