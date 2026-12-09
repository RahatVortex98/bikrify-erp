# Verification — Phase 6: Accounting & Financial Management

Date: 2026-12-09. Environment: PHP 8.3.6, Laravel 12.76, SQLite (local dev;
live MySQL 8 verification remains outstanding — see Limitations).

## Commands executed

```bash
php artisan migrate --force            # 2026_12_09_000501_create_phase6_accounting applied
php artisan migrate:rollback --step=1 --force   # rolled back cleanly
php artisan migrate --force            # re-applied
php artisan migrate:fresh --seed --force       # PlatformSeeder OK: 20 permissions, 4 plans
php artisan route:list                 # 96 routes (84 after Phase 5 + 12 accounting/expenses)
php artisan test                       # full suite (see below)
```

## Test results

```
php artisan test
Tests: 195 passed (787 assertions)
```

Breakdown: 150 Phase 1–5 tests unchanged and passing; 45 new Phase 6
tests — `AccountingEngineTest` (25: chart of accounts, journal invariants,
reversal, locked periods, idempotency, permissions, branch authorization,
tenant isolation, expenses incl. accrual-then-pay clearing, cash/bank,
reports, Livewire page loads, Basic-plan route blocking) and
`AccountingIntegrationTest` (20: purchase receipt/partial/payment/return,
cash/credit/split sales, historical-cost COGS, customer payments, sale
returns incl. damaged goods, cancellation, duplicate-sale prevention,
SME no-op, customer/supplier advances, opening balances, register
shortage, entitlement gating of reports).

Authenticated GET smoke (in `AccountingEngineTest`): accounting dashboard,
chart, journals, ledger, reports, cash & bank, receivables, payables,
settings, expenses, and CSV export all return 200 for an accounting-enabled
tenant; the accounting dashboard returns 403 for a Basic-plan tenant while
expenses (in all plans) returns 200.

## Acceptance criteria — status

- Double-entry engine (balanced, ≥2 lines, positive amounts, immutable
  posted entries, reversals, locked periods, idempotency): **verified by tests**.
- Configurable chart of accounts (hierarchy, circular prevention, duplicate
  codes, system protection, tenant isolation): **verified by tests**.
- Manual journals create/post/reverse: **verified by tests**.
- Every completed purchase / sale / customer payment / supplier payment /
  return / expense generates correct entries: **verified by tests**,
  including COGS from cost snapshots and damaged-return inventory behavior.
- Cash & bank reconcile; trial balance balanced; P&L correct; balance sheet
  equation holds: **verified by tests** (see Limitations for branch/FY edges).
- AR/AP reconcile with the GL: **verified by tests** (AP on a
  goods-received basis; see `docs/ACCOUNTING.md` §7).
- Posted immutability, tenant/branch isolation, idempotency: **verified**.
- Phases 1–5 intact: all 150 earlier tests pass unmodified.
- Documentation: `docs/ACCOUNTING.md` (architecture, schema/ERD, CoA
  defaults, lifecycle, posting rules, reversal, opening balances, reports,
  permissions, isolation, limitations, new-tenant init), `docs/ARCHITECTURE.md`
  §14, `docs/ER_DIAGRAM.md`, `DEVELOPMENT_LOG.md`, `README.md`.

## Bugs found and fixed during Phase 6 testing

1. `postedLinesQuery` excluded reversed entries — balances were wrong
   after a reversal. Fixed to include posted + reversed.
2. Accrued-then-paid expenses re-posted the same idempotency key and never
   cleared AP. Fixed with a separate `expense-pay:{id}` clearing journal.
3. Cash-flow opening balance double-counted when no start date was given.
   Fixed (opening = 0 when no `from`).
4. `CashBankService::nextChildCode` used SQLite-only `GLOB`. Replaced with
   portable PHP code parsing.
5. `JournalService::reverse` read an unguarded `$data['description']` key.
6. `AccountingService::updateAccount` accepted unwhitelisted fields
   (tenant_id/is_system/type). Whitelisted to code/name/description/
   parent/is_active/normal_balance.

## Limitations (carried into the handover report)

- Live MySQL 8 verification not performed; true parallel concurrency
  untested. Evidence: idempotency keys, unique constraints, row locks.
- No payment gateway; no bank/bKash/Nagad API; no NBR/Mushak/VAT/legal or
  pharmacy compliance claimed.
- Accounting is a no-op for tenants without the accounting module
  (Basic/SME); their operational flows are unchanged.
- AP aging/GL are goods-received based; supplier operational ledger is
  PO-total based.
- Balance sheet carries only the current fiscal year's profit to equity;
  branch-filtered balance sheets may not balance. Group accounts can be
  posted to. Recurring expenses are configuration only.
- Pre-Phase 6 tenants with existing accounts do not get default cash/bank
  accounts, expense categories, or tax rate backfilled.
- Phase 4/5 limitations carry over (single-location POs, no landed-cost
  allocation, counts do not freeze location, exchange excess credit
  forfeited for walk-in sales, cancelling a paid sale does not auto-refund,
  no receipt-printer hardware, CSV-only exports).

## Secret audit (pre-push)

No tracked `.env`, SQLite database, `vendor/`, or `node_modules/`.
`git grep` for token patterns found only references inside prior
verification docs describing the audit itself. No credentials, tokens, or
authorization codes in project files or logs.

## Git

Code commit and docs commit hashes, and the GitHub push verification, are
recorded in the Phase 6 handover report.
