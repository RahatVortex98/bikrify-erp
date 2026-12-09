<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\CashBankAccount;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\SalaryAdvance;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payroll runs. Every generated run snapshots the salary structure,
 * attendance, leave, earnings, deductions and calculation details at
 * generation time, so later changes to structures or attendance never
 * rewrite history. Approved and paid runs are immutable: corrections
 * happen only through supplementary runs. All money uses 2-decimal
 * strings; journal posting follows the Phase 6 engine and is a no-op
 * when the accounting module is disabled.
 *
 * Accounting policy (documented in docs/HR_PAYROLL.md):
 *  approval: Dr Salary Expense (gross − non-advance deductions)
 *            / Cr Salary Payable (net + advance recoveries)
 *  payment:  Dr Salary Payable / Cr Cash-Bank (net)
 *            / Cr Employee Advances (recoveries)
 */
final class PayrollService
{
    public function __construct(
        private HrService $hr,
        private AccountingPostingService $posting,
        private EntitlementService $entitlements,
    ) {}

    private function requirePayroll(Tenant $tenant, User $actor, string $permission): void
    {
        $this->hr->requireHr($tenant, $actor);
        $this->hr->requirePermission($actor, $permission);
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    // ------------------------------------------------------------------
    // Run generation (snapshots)
    // ------------------------------------------------------------------

    /**
     * Generate a draft run for a month (YYYY-MM). Employees without a
     * salary structure covering the period end are skipped and reported.
     * Returns ['run' => PayrollRun, 'skipped' => string[]].
     */
    public function generateRun(Tenant $tenant, User $actor, array $data): array
    {
        $this->requirePayroll($tenant, $actor, 'hr.payroll');
        $month = $data['month'];
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            throw ValidationException::withMessages(['month' => 'Month must be in YYYY-MM format.']);
        }
        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : null;
        if ($branchId) {
            BranchAccess::assertCanAccessBranch($actor, $branchId);
        }
        $start = $month.'-01';
        $end = \Carbon\Carbon::parse($start)->endOfMonth()->toDateString();
        if ($start > now()->toDateString()) {
            throw ValidationException::withMessages(['month' => 'Payroll cannot be generated for a future month.']);
        }
        $existing = PayrollRun::where('tenant_id', $tenant->id)->where('month', $month)
            ->where('is_supplementary', false)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNull('branch_id'))
            ->first();
        if ($existing) {
            throw ValidationException::withMessages(['month' => 'A payroll run already exists for this month and branch. Regenerate the draft or correct it with a supplementary run.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $month, $start, $end, $branchId): array {
            $run = PayrollRun::create([
                'tenant_id' => $tenant->id, 'branch_id' => $branchId,
                'period_start' => $start, 'period_end' => $end, 'month' => $month,
                'status' => PayrollRun::DRAFT, 'is_supplementary' => false,
                'idempotency_key' => 'payroll:'.$month.':'.($branchId ?? 'all').':'.uniqid(),
            ]);
            $skipped = [];
            $employees = $this->runEmployees($tenant, $actor, $branchId, $end);
            foreach ($employees as $employee) {
                $structure = $this->hr->structureForDate($employee, $end);
                if (! $structure) {
                    $skipped[] = $employee->name.' ('.$employee->employee_code.') — no salary structure';
                    continue;
                }
                $this->createItem($run, $employee, $structure, $start, $end);
            }
            $this->refreshTotals($run);
            AuditService::log('hr.payroll_generated', $tenant->id, $actor, PayrollRun::class, $run->id, null, ['month' => $month, 'branch_id' => $branchId, 'items' => $run->items()->count()]);

            return ['run' => $run->fresh(), 'skipped' => $skipped];
        });
    }

    private function runEmployees(Tenant $tenant, User $actor, ?int $branchId, string $asOf): \Illuminate\Support\Collection
    {
        $query = Employee::where('tenant_id', $tenant->id)->where('status', Employee::ACTIVE)
            ->where('joining_date', '<=', $asOf)->orderBy('name');
        if ($branchId) {
            $query->where('branch_id', $branchId);
        } elseif (! $actor->canManageTenant()) {
            $query->whereIn('branch_id', $actor->accessibleBranchIds());
        }

        return $query->get();
    }

    /** Compute one snapshotted payroll item from structure + attendance + leave + advances. */
    private function createItem(PayrollRun $run, Employee $employee, \App\Models\SalaryStructure $structure, string $start, string $end): PayrollItem
    {
        $tenant = $run->tenant;
        $settings = $this->hr->settings($tenant);
        $basic = $this->money($structure->basic_salary);
        $earnings = [['name' => 'Basic salary', 'amount' => $basic, 'calculation' => 'fixed']];
        $gross = $basic;
        $deductionLines = [];
        $componentDeductions = '0';
        foreach ($structure->components as $component) {
            $amount = $component->resolvedAmount($basic);
            if ($component->kind === \App\Models\SalaryComponent::EARNING) {
                $earnings[] = ['name' => $component->name, 'amount' => $amount, 'calculation' => $component->calculation];
                $gross = bcadd($gross, $amount, 2);
            } else {
                $deductionLines[] = ['name' => $component->name, 'amount' => $amount, 'calculation' => $component->calculation];
                $componentDeductions = bcadd($componentDeductions, $amount, 2);
            }
        }

        $summary = $this->hr->attendanceSummary($employee, $start, $end);
        $leave = $this->hr->leaveDaysInPeriod($employee, $start, $end);
        $workingDays = max(1, $summary['working_days']);
        $dailyRate = bcdiv($gross, (string) $workingDays, 4);
        $absentDays = (float) $summary['counts'][AttendanceRecord::ABSENT] + 0.5 * (float) $summary['counts'][AttendanceRecord::HALF_DAY];
        $absenceDeduction = number_format($absentDays * (float) $dailyRate, 2, '.', '');
        $lateDeductionDays = $settings['lates_per_deduction_day'] > 0
            ? (int) floor($summary['countable_lates'] / $settings['lates_per_deduction_day'])
            : 0;
        $lateDeduction = number_format($lateDeductionDays * (float) $dailyRate, 2, '.', '');
        $unpaidLeaveDeduction = number_format($leave['unpaid'] * (float) $dailyRate, 2, '.', '');

        $deductions = bcadd(bcadd(bcadd($componentDeductions, $absenceDeduction, 2), $lateDeduction, 2), $unpaidLeaveDeduction, 2);
        if (bccomp($deductions, $gross, 2) > 0) {
            $deductions = $gross;
        }
        $netBeforeRecovery = bcsub($gross, $deductions, 2);

        // Advance recovery: FIFO across outstanding advances, capped by
        // the configured percentage of net-before-recovery.
        $outstanding = SalaryAdvance::where('tenant_id', $tenant->id)->where('employee_id', $employee->id)
            ->whereIn('status', [SalaryAdvance::PAID, SalaryAdvance::PARTIALLY_RECOVERED])
            ->orderBy('advance_date')->orderBy('id')->get();
        $totalOutstanding = '0';
        foreach ($outstanding as $advance) {
            $totalOutstanding = bcadd($totalOutstanding, $advance->outstanding(), 2);
        }
        $cap = bcmul($netBeforeRecovery, number_format($settings['advance_recovery_cap_percent'] / 100, 4, '.', ''), 2);
        $recovery = $totalOutstanding;
        if (bccomp($recovery, $cap, 2) > 0) {
            $recovery = $cap;
        }
        if (bccomp($recovery, $netBeforeRecovery, 2) > 0) {
            $recovery = $netBeforeRecovery;
        }
        if (bccomp($recovery, '0', 2) < 0) {
            $recovery = '0';
        }
        $allocations = [];
        $remaining = $recovery;
        foreach ($outstanding as $advance) {
            if (bccomp($remaining, '0', 2) <= 0) {
                break;
            }
            $take = $advance->outstanding();
            if (bccomp($take, $remaining, 2) > 0) {
                $take = $remaining;
            }
            $allocations[] = ['advance_id' => $advance->id, 'amount' => $take];
            $remaining = bcsub($remaining, $take, 2);
        }
        $net = bcsub($netBeforeRecovery, $recovery, 2);

        $snapshot = [
            'employee' => ['code' => $employee->employee_code, 'name' => $employee->name, 'branch_id' => $employee->branch_id],
            'structure' => [
                'id' => $structure->id, 'effective_from' => $structure->effective_from->toDateString(),
                'effective_to' => $structure->effective_to?->toDateString(), 'basic_salary' => $basic,
            ],
            'attendance' => [
                'working_days' => $summary['working_days'], 'counts' => $summary['counts'],
                'countable_lates' => $summary['countable_lates'],
                'late_threshold_minutes' => $settings['late_threshold_minutes'],
                'lates_per_deduction_day' => $settings['lates_per_deduction_day'],
            ],
            'leave' => $leave,
            'earnings' => $earnings,
            'deductions' => array_merge($deductionLines, [
                ['name' => 'Absence deduction', 'amount' => $absenceDeduction, 'calculation' => 'daily_rate', 'days' => $absentDays],
                ['name' => 'Late deduction', 'amount' => $lateDeduction, 'calculation' => 'daily_rate', 'days' => $lateDeductionDays],
                ['name' => 'Unpaid leave deduction', 'amount' => $unpaidLeaveDeduction, 'calculation' => 'daily_rate', 'days' => $leave['unpaid']],
            ]),
            'daily_rate' => number_format((float) $dailyRate, 2, '.', ''),
            'advance_recovery' => $recovery,
            'advance_allocations' => $allocations,
            'calculation' => 'gross = basic + earnings; deductions capped at gross; net = gross − deductions − advance recovery.',
        ];

        return PayrollItem::create([
            'tenant_id' => $tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id,
            'salary_structure_id' => $structure->id, 'snapshot' => $snapshot,
            'gross_pay' => $gross, 'deductions_total' => $deductions,
            'advance_recovery' => $recovery, 'net_pay' => $net, 'status' => 'pending',
        ]);
    }

    private function refreshTotals(PayrollRun $run): void
    {
        $run->update([
            'total_gross' => $run->items()->sum('gross_pay'),
            'total_deductions' => $run->items()->sum('deductions_total'),
            'total_net' => $run->items()->sum('net_pay'),
        ]);
    }

    public function regenerateDraftRun(PayrollRun $run, User $actor): PayrollRun
    {
        $this->requirePayroll($run->tenant, $actor, 'hr.payroll');
        if (! $run->isDraft()) {
            throw ValidationException::withMessages(['run' => 'Only a draft payroll run can be regenerated. Approved or paid runs are immutable; use a supplementary run.']);
        }

        return DB::transaction(function () use ($run, $actor): PayrollRun {
            $run->items()->delete();
            $employees = $this->runEmployees($run->tenant, $actor, $run->branch_id, $run->period_end->toDateString());
            foreach ($employees as $employee) {
                $structure = $this->hr->structureForDate($employee, $run->period_end->toDateString());
                if ($structure) {
                    $this->createItem($run->fresh(), $employee, $structure, $run->period_start->toDateString(), $run->period_end->toDateString());
                }
            }
            $this->refreshTotals($run->fresh());
            AuditService::log('hr.payroll_regenerated', $run->tenant_id, $actor, PayrollRun::class, $run->id, null, ['month' => $run->month]);

            return $run->fresh();
        });
    }

    public function deleteDraftRun(PayrollRun $run, User $actor): void
    {
        $this->requirePayroll($run->tenant, $actor, 'hr.payroll');
        if (! $run->isDraft()) {
            throw ValidationException::withMessages(['run' => 'Only a draft payroll run can be deleted.']);
        }
        $run->delete();
        AuditService::log('hr.payroll_deleted', $run->tenant_id, $actor, PayrollRun::class, $run->id, null, ['month' => $run->month]);
    }

    // ------------------------------------------------------------------
    // Approval & payment
    // ------------------------------------------------------------------

    public function approveRun(PayrollRun $run, User $actor): PayrollRun
    {
        $this->requirePayroll($run->tenant, $actor, 'hr.payroll');
        if ($run->status === PayrollRun::APPROVED || $run->status === PayrollRun::PAID) {
            return $run; // Idempotent: approving an approved run is a no-op.
        }
        if (! $run->isDraft()) {
            throw ValidationException::withMessages(['run' => 'Only a draft payroll run can be approved.']);
        }

        return DB::transaction(function () use ($run, $actor): PayrollRun {
            $locked = PayrollRun::where('id', $run->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PayrollRun::DRAFT) {
                return $locked;
            }
            $journal = $this->posting->postPayrollApproval($locked, $actor);
            $locked->update([
                'status' => PayrollRun::APPROVED, 'approved_by' => $actor->id, 'approved_at' => now(),
                'journal_entry_id' => $journal?->id,
            ]);
            AuditService::log('hr.payroll_approved', $locked->tenant_id, $actor, PayrollRun::class, $locked->id, null, ['month' => $locked->month, 'journal_entry_id' => $journal?->id]);

            return $locked->fresh();
        });
    }

    public function payRun(PayrollRun $run, User $actor, array $data): PayrollRun
    {
        $this->requirePayroll($run->tenant, $actor, 'hr.payroll');
        if ($run->status === PayrollRun::PAID) {
            return $run; // Idempotent.
        }
        if ($run->status !== PayrollRun::APPROVED) {
            throw ValidationException::withMessages(['run' => 'Only an approved payroll run can be paid.']);
        }
        $account = CashBankAccount::where('tenant_id', $run->tenant_id)->findOrFail((int) ($data['cash_bank_account_id'] ?? 0));
        if ($run->branch_id && $account->branch_id && $account->branch_id !== $run->branch_id) {
            throw ValidationException::withMessages(['cash_bank_account_id' => 'The payment account belongs to another branch.']);
        }

        return DB::transaction(function () use ($run, $actor, $account, $data): PayrollRun {
            $locked = PayrollRun::where('id', $run->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === PayrollRun::PAID) {
                return $locked;
            }
            $locked->update([
                'payment_method' => $data['payment_method'] ?? 'bank',
                'cash_bank_account_id' => $account->id,
            ]);
            $journal = $this->posting->postPayrollPayment($locked->fresh(), $actor);
            foreach ($locked->items()->with('employee')->get() as $item) {
                $item->update(['status' => 'paid', 'paid_at' => now()]);
                $this->applyAdvanceRecovery($item);
            }
            $locked->update([
                'status' => PayrollRun::PAID, 'paid_by' => $actor->id, 'paid_at' => now(),
                'payment_journal_entry_id' => $journal?->id,
            ]);
            AuditService::log('hr.payroll_paid', $locked->tenant_id, $actor, PayrollRun::class, $locked->id, null, ['month' => $locked->month, 'payment_journal_entry_id' => $journal?->id]);

            return $locked->fresh();
        });
    }

    /** Apply a paid item's snapshotted advance allocations to the advance records. */
    private function applyAdvanceRecovery(PayrollItem $item): void
    {
        foreach ($item->snapshot['advance_allocations'] ?? [] as $allocation) {
            $advance = SalaryAdvance::where('tenant_id', $item->tenant_id)->find($allocation['advance_id']);
            if (! $advance || ! $advance->isRecoverable()) {
                continue;
            }
            $advance->recovered_amount = bcadd($this->money($advance->recovered_amount), $this->money($allocation['amount']), 2);
            $advance->status = bccomp($this->money($advance->recovered_amount), $this->money($advance->amount), 2) >= 0
                ? SalaryAdvance::RECOVERED : SalaryAdvance::PARTIALLY_RECOVERED;
            $advance->save();
        }
    }

    // ------------------------------------------------------------------
    // Supplementary runs (corrections)
    // ------------------------------------------------------------------

    /**
     * A supplementary run corrects an approved/paid run. Items are
     * explicit adjustments (earnings/deductions) with their own snapshot
     * notes; they follow the same approve/pay lifecycle and are
     * immutable once approved.
     */
    public function createSupplementaryRun(Tenant $tenant, User $actor, array $data): PayrollRun
    {
        $this->requirePayroll($tenant, $actor, 'hr.payroll');
        $corrects = PayrollRun::where('tenant_id', $tenant->id)->findOrFail((int) $data['corrects_run_id']);
        if (! in_array($corrects->status, [PayrollRun::APPROVED, PayrollRun::PAID], true)) {
            throw ValidationException::withMessages(['corrects_run_id' => 'A supplementary run can only correct an approved or paid payroll run.']);
        }
        $month = $data['month'];
        $start = $month.'-01';
        $end = \Carbon\Carbon::parse($start)->endOfMonth()->toDateString();

        return DB::transaction(function () use ($tenant, $actor, $data, $corrects, $month, $start, $end): PayrollRun {
            $run = PayrollRun::create([
                'tenant_id' => $tenant->id, 'branch_id' => $corrects->branch_id,
                'period_start' => $start, 'period_end' => $end, 'month' => $month,
                'status' => PayrollRun::DRAFT, 'is_supplementary' => true, 'corrects_run_id' => $corrects->id,
                'idempotency_key' => 'payroll-supp:'.$corrects->id.':'.uniqid(),
            ]);
            foreach ($data['items'] ?? [] as $line) {
                $employee = Employee::where('tenant_id', $tenant->id)->findOrFail((int) $line['employee_id']);
                BranchAccess::assertCanAccessBranch($actor, $employee->branch_id);
                $earnings = [];
                $gross = '0';
                foreach ($line['earnings'] ?? [] as $earning) {
                    $amount = $this->money($earning['amount'] ?? 0);
                    $earnings[] = ['name' => $earning['name'], 'amount' => $amount, 'calculation' => 'adjustment'];
                    $gross = bcadd($gross, $amount, 2);
                }
                $deductionLines = [];
                $deductions = '0';
                foreach ($line['deductions'] ?? [] as $deduction) {
                    $amount = $this->money($deduction['amount'] ?? 0);
                    $deductionLines[] = ['name' => $deduction['name'], 'amount' => $amount, 'calculation' => 'adjustment'];
                    $deductions = bcadd($deductions, $amount, 2);
                }
                PayrollItem::create([
                    'tenant_id' => $tenant->id, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id,
                    'salary_structure_id' => null,
                    'snapshot' => [
                        'employee' => ['code' => $employee->employee_code, 'name' => $employee->name, 'branch_id' => $employee->branch_id],
                        'supplementary' => true, 'corrects_run_id' => $corrects->id,
                        'notes' => $line['notes'] ?? 'Supplementary correction',
                        'earnings' => $earnings, 'deductions' => $deductionLines,
                        'attendance' => null, 'leave' => null, 'advance_recovery' => '0.00', 'advance_allocations' => [],
                        'calculation' => 'Supplementary adjustment: net = adjustment earnings − adjustment deductions.',
                    ],
                    'gross_pay' => $gross, 'deductions_total' => $deductions,
                    'advance_recovery' => '0', 'net_pay' => bcsub($gross, $deductions, 2), 'status' => 'pending',
                ]);
            }
            $this->refreshTotals($run);
            AuditService::log('hr.payroll_supplementary_created', $tenant->id, $actor, PayrollRun::class, $run->id, null, ['month' => $month, 'corrects_run_id' => $corrects->id]);

            return $run->fresh();
        });
    }

    // ------------------------------------------------------------------
    // Salary advances
    // ------------------------------------------------------------------

    public function createAdvance(Employee $employee, User $actor, array $data): SalaryAdvance
    {
        $this->requirePayroll($employee->tenant, $actor, 'hr.payroll');
        BranchAccess::assertCanAccessBranch($actor, $employee->branch_id);
        if ((float) ($data['amount'] ?? 0) <= 0) {
            throw ValidationException::withMessages(['amount' => 'Advance amount must be greater than zero.']);
        }
        $advance = SalaryAdvance::create([
            'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id,
            'amount' => (float) $data['amount'], 'advance_date' => $data['advance_date'] ?? now()->toDateString(),
            'status' => SalaryAdvance::DRAFT, 'payment_method' => $data['payment_method'] ?? 'cash',
            'cash_bank_account_id' => $data['cash_bank_account_id'] ?? null,
            'notes' => $data['notes'] ?? null, 'idempotency_key' => 'sadv:'.uniqid(),
        ]);
        AuditService::log('hr.advance_created', $employee->tenant_id, $actor, SalaryAdvance::class, $advance->id, null, ['employee_id' => $employee->id, 'amount' => $advance->amount]);

        return $advance;
    }

    public function approveAdvance(SalaryAdvance $advance, User $actor): SalaryAdvance
    {
        $this->requirePayroll($advance->tenant, $actor, 'hr.payroll');
        if ($advance->status !== SalaryAdvance::DRAFT) {
            throw ValidationException::withMessages(['status' => 'Only a draft advance can be approved.']);
        }
        $advance->update(['status' => SalaryAdvance::APPROVED, 'approved_by' => $actor->id]);
        AuditService::log('hr.advance_approved', $advance->tenant_id, $actor, SalaryAdvance::class, $advance->id, null, ['employee_id' => $advance->employee_id]);

        return $advance->fresh();
    }

    public function rejectAdvance(SalaryAdvance $advance, User $actor): SalaryAdvance
    {
        $this->requirePayroll($advance->tenant, $actor, 'hr.payroll');
        if ($advance->status !== SalaryAdvance::DRAFT) {
            throw ValidationException::withMessages(['status' => 'Only a draft advance can be rejected.']);
        }
        $advance->update(['status' => SalaryAdvance::REJECTED]);
        AuditService::log('hr.advance_rejected', $advance->tenant_id, $actor, SalaryAdvance::class, $advance->id, null, ['employee_id' => $advance->employee_id]);

        return $advance->fresh();
    }

    /** Pay an approved advance: Dr Employee Advances / Cr Cash-Bank. Idempotent. */
    public function payAdvance(SalaryAdvance $advance, User $actor, array $data = []): SalaryAdvance
    {
        $this->requirePayroll($advance->tenant, $actor, 'hr.payroll');
        if ($advance->status === SalaryAdvance::PAID || $advance->status === SalaryAdvance::PARTIALLY_RECOVERED || $advance->status === SalaryAdvance::RECOVERED) {
            return $advance;
        }
        if ($advance->status !== SalaryAdvance::APPROVED) {
            throw ValidationException::withMessages(['status' => 'Only an approved advance can be paid.']);
        }
        $account = null;
        if (! empty($data['cash_bank_account_id'])) {
            $account = CashBankAccount::where('tenant_id', $advance->tenant_id)->findOrFail((int) $data['cash_bank_account_id']);
        } elseif ($advance->cash_bank_account_id) {
            $account = $advance->cashBankAccount;
        }
        if (! $account) {
            throw ValidationException::withMessages(['cash_bank_account_id' => 'A cash/bank account is required to pay a salary advance.']);
        }

        return DB::transaction(function () use ($advance, $actor, $account, $data): SalaryAdvance {
            $locked = SalaryAdvance::where('id', $advance->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, [SalaryAdvance::PAID, SalaryAdvance::PARTIALLY_RECOVERED, SalaryAdvance::RECOVERED], true)) {
                return $locked;
            }
            $locked->update(['cash_bank_account_id' => $account->id, 'payment_method' => $data['payment_method'] ?? $locked->payment_method]);
            $journal = $this->posting->postSalaryAdvance($locked->fresh(), $actor);
            $locked->update(['status' => SalaryAdvance::PAID, 'paid_at' => now(), 'journal_entry_id' => $journal?->id]);
            AuditService::log('hr.advance_paid', $locked->tenant_id, $actor, SalaryAdvance::class, $locked->id, null, ['employee_id' => $locked->employee_id, 'journal_entry_id' => $journal?->id]);

            return $locked->fresh();
        });
    }

    public function outstandingAdvances(Employee $employee): string
    {
        $total = '0';
        foreach (SalaryAdvance::where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->whereIn('status', [SalaryAdvance::PAID, SalaryAdvance::PARTIALLY_RECOVERED])->get() as $advance) {
            $total = bcadd($total, $advance->outstanding(), 2);
        }

        return number_format((float) $total, 2, '.', '');
    }

    // ------------------------------------------------------------------
    // Payslip access control
    // ------------------------------------------------------------------

    /**
     * Salary data is sensitive: owners/admins and hr.payroll holders may
     * view payslips (branch-scoped for non-managers), and the linked
     * employee themself may view only their own. hr.view alone never
     * grants payslip access to another employee's salary data.
     */
    public function canViewPayslip(PayrollItem $item, User $actor): bool
    {
        if ($actor->tenant_id !== $item->tenant_id && ! $actor->isPlatformAdmin()) {
            return false;
        }
        if ($item->employee->user_id !== null && $item->employee->user_id === $actor->id) {
            return true;
        }
        if ($actor->canManageTenant()) {
            return true;
        }
        if ($actor->hasPermission('hr.payroll')) {
            return in_array($item->employee->branch_id, $actor->accessibleBranchIds(), true);
        }

        return false;
    }

    public function payslipsQuery(Tenant $tenant, User $actor, array $filters = []): \Illuminate\Database\Eloquent\Builder
    {
        $this->hr->requireHr($tenant, $actor);
        $query = PayrollItem::where('tenant_id', $tenant->id)->with(['employee', 'run']);
        if ($actor->canManageTenant()) {
            // Full access.
        } elseif ($actor->hasPermission('hr.payroll')) {
            $branchIds = $actor->accessibleBranchIds();
            $query->whereHas('employee', fn ($q) => $q->whereIn('branch_id', $branchIds));
        } else {
            $query->whereHas('employee', fn ($q) => $q->where('user_id', $actor->id));
        }
        if (! empty($filters['month'])) {
            $query->whereHas('run', fn ($q) => $q->where('month', $filters['month']));
        }

        return $query->orderByDesc('id');
    }

    public function runsQuery(Tenant $tenant, User $actor, array $filters = []): \Illuminate\Database\Eloquent\Builder
    {
        $this->hr->requireHr($tenant, $actor);
        $this->hr->requirePermission($actor, 'hr.view');
        $query = PayrollRun::where('tenant_id', $tenant->id)->with('branch');
        if (! $actor->canManageTenant() && ! $actor->hasPermission('hr.payroll')) {
            $query->whereIn('branch_id', $actor->accessibleBranchIds())->orWhereNull('branch_id');
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('period_start')->orderByDesc('id');
    }
}
