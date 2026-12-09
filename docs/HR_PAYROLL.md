# HR & Payroll — Phase 7

Bikrify ERP's HR & payroll module (Phase 7). One shared codebase, strict
multi-tenancy (`tenant_id` on every record, `BranchAccess` for branch
authorization), entitlement-gated to the `hr` module (Professional and
Enterprise plans; `hr.payroll` feature). No statutory payroll, tax, or
labour-law compliance is claimed: all amounts, allowances, deductions
and rules are tenant-configured.

## 1. What it covers

- **Employees** — departments, designations, employee codes (unique per
  tenant), joining date, employment type, status (active/inactive/
  terminated), optional link to a tenant user account, private
  documents on the local private disk
  (`hr-documents/{tenant_id}/{employee_id}/…`).
- **Salary structures** — effective-dated, versioned. Components are
  earnings or deductions, each `fixed` or `percent_of_basic`.
- **Attendance** — one record per employee per day; check-in/out times;
  late minutes computed from the configured shift start.
- **Leave** — leave types (paid/unpaid, yearly allowance), requests with
  approval, remaining balances.
- **Salary advances** — tracked separately from pay, recovered only
  through payroll.
- **Payroll runs** — monthly, snapshotted, draft → approved → paid.
  Corrections use supplementary runs; approved/paid runs are immutable.
- **Accounting integration** — approval, payment and advance journals
  through the Phase 6 double-entry engine (§6).

## 2. Salary structures and historical preservation

A structure has `effective_from` and optional `effective_to`, a basic
salary, and components. Rules enforced by `HrService`:

- Effective periods for one employee must not overlap. Creating a
  structure whose start date falls after an open-ended structure
  closes that structure the day before the new one starts.
- The structure covering a date is the latest `effective_from` on or
  before that date whose range includes it.
- A structure referenced by any payroll item can never be edited or
  deleted. To change pay, create a new structure with a later effective
  date. Earlier structures stay in history exactly as they were.
- Payroll generation resolves the structure covering the period **end**
  date and snapshots it into the payroll item (§5).

## 3. Attendance and leave rules

Configurable per tenant in HR Settings (`TenantSetting` keys `hr.*`):

| Setting | Key | Default |
|---|---|---|
| Working days (PHP weekday numbers, 0 = Sunday) | `hr.working_days` | Sat–Thu `[6,0,1,2,3,4]` |
| Shift start | `hr.shift_start` | `09:00` |
| Late threshold (minutes) | `hr.late_threshold_minutes` | `15` |
| Lates per deduction day (0 disables) | `hr.lates_per_deduction_day` | `3` |
| Advance recovery cap (% of net-before-recovery) | `hr.advance_recovery_cap_percent` | `100` |

Attendance: a record's `minutes_late` is check-in minus shift start
(0 when on time or early). A record with check-in past the shift start
is marked `late`. Only lates beyond the threshold count toward the
deduction policy. Duplicate records for an employee/day and future
dates are rejected.

Leave: requests may not overlap another pending/approved request for
the same employee. Approval checks the paid balance for the calendar
year (allowance minus approved days). Payroll counts approved leave
only on working days inside the period, split paid/unpaid.

## 4. Salary advances

Lifecycle: draft → approved → paid (→ partially recovered → recovered),
or draft → rejected. Paying an approved advance posts
Dr Employee Advances / Cr Cash-Bank (idempotency key
`salary-advance:{id}`) and is idempotent. Advances are never netted
outside payroll: recovery happens only when a payroll run pays, using
the allocations snapshotted at generation time (FIFO across
outstanding advances, capped by the configured percentage of
net-before-recovery). The advance record's `recovered_amount` and
status update only when the run is paid.

## 5. Payroll runs and snapshots

Generation (one non-supplementary run per month + branch; regenerating
a draft deletes and rebuilds its items from current data):

For each active employee joined on or before the period end, with a
structure covering the period end (employees without one are skipped
and reported):

1. **Gross** = basic + earnings components (percent-of-basic resolved
   against basic).
2. **Daily rate** = gross / working days in the month (configured
   working days). Deductions:
   - component deductions (fixed / percent-of-basic),
   - absence: absent days (half day = 0.5) × daily rate,
   - late: ⌊countable lates / lates-per-deduction-day⌋ × daily rate,
   - unpaid leave working days × daily rate.
   Total deductions are capped at gross.
3. **Advance recovery** = FIFO outstanding advances, capped at the
   configured % of (gross − deductions).
4. **Net** = gross − deductions − recovery.

The payroll item's `snapshot` JSON stores the employee, the structure
(id, effective dates, basic), the attendance summary, leave split,
earnings/deductions line lists, daily rate, recovery and allocations,
and a calculation note. Later edits to structures, attendance, leave
or settings never change a generated run; regenerating a draft does.

## 6. Accounting integration

Mappings (Phase 7): `salary_expense` → 5030 Salaries,
`salary_payable` → 2070 Salaries Payable, `employee_advances` → 1070
Employee Advances. The two accounts are default-chart additions and
are backfilled for existing tenants by the idempotent Phase 6
initialization (`ensureDefaults`).

| Event | Journal |
|---|---|
| Payroll approval | Dr Salary Expense (gross − non-advance deductions) / Cr Salary Payable (net + advance recoveries) |
| Payroll payment | Dr Salary Payable / Cr Cash-Bank (net) / Cr Employee Advances (recoveries) |
| Salary advance paid | Dr Employee Advances / Cr Cash-Bank |

Policy note: non-advance deductions (absence, late, unpaid leave,
configured deductions) reduce the salary expense — they are amounts
not earned — while advance recoveries remain a payable until the
payment journal settles them against Employee Advances. When the
accounting module is disabled, approval/payment post nothing and the
operational lifecycle works unchanged. Supplementary corrections may
produce signed amounts; the posting code flips the affected line's
side so every entry stays balanced. Approval and payment are
idempotent (re-approving/re-paying an approved/paid run returns the
existing run and posts no second journal).

## 7. Immutability and corrections

Draft runs can be regenerated or deleted. Approved and paid runs
cannot be regenerated, deleted, or edited. A correction is a
**supplementary run**: flagged `is_supplementary`, linked via
`corrects_run_id` to an approved/paid run, containing explicit
adjustment earnings/deductions per employee. It follows the same
approve/pay lifecycle (including journals) and is itself immutable
once approved. The original run's items and totals are never touched.

## 8. Access control

Permissions: `hr.view`, `hr.manage`, `hr.payroll` (seeded; `hr.view`
existed before Phase 7). Services require the `hr` module and the
relevant permission; managers/owners pass all checks. Branch scoping:
staff see/generate payroll only for assigned branches.

Payslips are the strictest surface. `PayrollService::canViewPayslip`
allows: the tenant owner/admin (any payslip), an `hr.payroll` holder
(only for employees in their assigned branches), and the linked
employee themself (only their own payslip). `hr.view` alone never
grants another employee's payslip. The payslip page
(`HrAccessController::payslip`) returns 404 for other tenants and 403
for unauthorized viewers. Employee documents use the same controller
pattern over private storage.

## 9. Pages and routes

Entitlement-gated (`entitled:module,hr`) under `/app/hr`: dashboard,
employees, attendance, leave, payroll, advances, settings, plus
`payslips/{item}` and `documents/{document}`. Livewire components:
`HrDashboard`, `EmployeeManager`, `AttendanceManager`, `LeaveManager`,
`PayrollManager`, `SalaryAdvanceManager`, `HrSettingsManager`.

## 10. Limitations

- No biometric/hardware attendance import; attendance is recorded
  manually in the app.
- No shift rostering, overtime rules, or statutory filings. Overtime,
  if needed, is a configured earning component.
- Leave balances do not carry forward across years; the yearly
  allowance resets each calendar year.
- Payroll runs are monthly only (one run per month + branch).
- Supplementary runs settle signed nets through the run's payment
  account; a negative net pays back from the account (Dr Cash-Bank in
  the payment journal).
- Live MySQL 8 verification and parallel-concurrency testing remain
  outstanding (production-readiness phase); local verification used
  SQLite.
