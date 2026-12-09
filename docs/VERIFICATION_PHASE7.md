# Verification — Phase 7 HR & Payroll

Date: 2026-12-09. Environment: Laravel 12.76, PHP 8.3.6, SQLite (local
dev). Live MySQL 8 verification remains outstanding and is preserved
for the production-readiness phase; nothing below claims MySQL proof.

## Scope verified

Employees, departments, designations, salary structures (effective
dates + history), attendance, leave, salary advances, snapshotted
payroll runs, supplementary corrections, accounting integration,
payslip/document access control, HR settings, entitlements, routes.

## Commands

- `php artisan migrate` — migration `2026_12_09_000601_create_phase7_hr_payroll`
  applied; rolled back and re-applied successfully (`migrate:status` Ran).
- `php artisan route:list` — 105 routes (96 after Phase 6 + 9 HR routes).
- `php artisan test` — **231 passed, 1013 assertions** (209/923 after the
  Phase 6 review + 22 new HR tests, 90 assertions).
- `php artisan test --filter=HrPayrollTest` — 22 passed, 90 assertions.

## New tests (tests/Feature/HrPayrollTest.php)

Employee code uniqueness + tenant isolation; department delete blocked
with employees; documents on private tenant storage + cross-tenant 404;
structure versioning (previous structure closed, overlap rejected,
correct structure by date); attendance duplicates/future dates/late
minutes; leave overlap + balance enforcement; HR settings validation +
working-day counts; payroll snapshot (gross 42000 / deductions 1000 /
net 41000 for 30000 basic + 40% house rent); absence/late deductions
(5846.15 / net 36153.85 at daily rate 42000/26); unpaid vs paid leave;
snapshot survival after structure change + edit forbidden once used;
employee without structure skipped and reported; advance journal
(Dr 1070 / Cr cash) + full recovery through payroll with approval
(Dr 5030 41000 / Cr 2070 41000) and payment (Dr 2070 / Cr cash /
Cr 1070) journals + idempotent re-approve/re-pay; partial recovery at
50% cap (20500 recovered, 9500 outstanding, partially recovered);
approved-run immutability (regenerate/delete rejected); supplementary
overpayment correction (−1000, signed journals, original untouched);
accounting-disabled tenant posts no journals; branch-scoped staff
blocked from other branches; payslip access (owner 200, other tenant
404, linked employee own 200 / other's 403, unlinked staff 403);
Basic tenant 403 on HR pages, Professional 200 on all 7 pages;
Livewire generate + approve; future-month rejection.

## Accounting evidence (from tests)

- Advance 5000: journal lines Dr `1070` 5000.00, balanced.
- Approval: Dr `5030` 41000.00 / Cr `2070` 41000.00.
- Payment: Dr `2070` 41000.00 / Cr cash account 36000.00 / Cr `1070`
  5000.00. Advance ends `recovered`, outstanding advances 0.00.
- Supplementary −1000: approval Cr `5030` 1000.00 / Dr `2070`
  1000.00; payment Cr `2070` 1000.00 / Dr cash 1000.00.

## Chart extension

Default chart 32 → 34 accounts (`1070` Employee Advances,
`2070` Salaries Payable), mappings 16 → 19. Phase 6 engine/review test
assertions updated accordingly (with comments); no test was weakened
or removed. Existing tenants receive the new accounts via the
idempotent `ensureDefaults` backfill; new tenants get them at
registration.

## Already-correct / preserved

- Phases 1–6 functionality intact: full suite passes with no
  regressions; the only Phase 6 test changes are the chart-count
  assertions above.
- No pharmacy or manufacturing work started; no production-readiness
  work started.
- No payment gateway, compliance, or statutory payroll claims.

## Known limitations

See `docs/HR_PAYROLL.md` §10. In addition, from earlier phases:
posted-entry immutability is service-layer only; draft creation does
not assert period-open until posting; expense/cash-bank party/branch
validation gaps noted in Phase 6 remain unchanged.
