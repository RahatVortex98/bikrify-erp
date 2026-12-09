# Verification — Phase 5: Sales Management & Point of Sale

Frozen evidence for the Phase 5 handover. Code commit:
`1f430588aaf09d58f4e284f1c9a69c9eb4cfc83b` (branch `main`, working tree
clean at commit time). Verified 2026-12-09 on the local sandbox (PHP 8.3.6,
Laravel 12.76, SQLite dev database).

## 0. Pre-conditions (standing requirements)

1. Commits `6aa25fa`, `cb45fde`, `39fc05c`, `be61ec0` preserved:
   `git log` shows all six Phase 1–4 commits unrewritten.
2. GitHub push only after authorization: the user completed the
   official device flow in an earlier phase (account RahatVortex98);
   Phase 5 is committed locally first, then pushed, then verified with
   `git ls-remote origin HEAD` before the handover report claims it.
3. Remote contains the complete history: verified by comparing local
   and remote HEAD hashes after pushing.
4. No credentials exposed: `git ls-files` shows no `.env`, database,
   key or token files; `git grep` for token/code patterns (`ghp_`,
   `github_pat_`, device codes, `APP_KEY=`) across tracked files
   returns nothing. The `gh` credential lives in the CLI's own config
   outside the repository and was never read, printed or copied.

## 1. Test evidence

Command: `php artisan test`

Result: **150 passed (553 assertions)** — 109 Phase 1–4 tests still
passing + 41 new Phase 5 tests (120 assertions) across
`SalesPosTest` (28) and `SalesSecurityTest` (13), covering: checkout
and server-side totals, barcode lookup via the Livewire POS terminal,
variants, discounts/taxes, split/partial payments, customer dues and
credit limits, FEFO, expired-batch blocking, serial sales and returns,
full/partial returns, refunds, store credit, exchanges, cancellation
reversals, held-cart reservations, cash register open/close with
differences, duplicate-submission protection, sequential over-draw
protection, tenant isolation, branch authorization, entitlement
enforcement (discounts, partial payments, returns), audit logging,
negative-stock setting enabled and disabled, batch/serial bypass
attempts under negative stock, and prescription-reference enforcement.

## 2. Migration verification

- `php artisan migrate` applied `2026_12_09_000401_create_phase5_sales`
  and `2026_12_09_000402_add_sale_item_serials_prescription`.
- `php artisan migrate:rollback --step=1` then `migrate` re-applied
  cleanly; `php artisan migrate:fresh --seed` re-applied cleanly and the
  full suite re-passed (150 tests). Dev database holds seeded platform
  data only.

## 3. Findings fixed during Phase 5

- `SaleItem` fillable was missing `serial_numbers`/`prescription_ref`,
  so mass assignment silently dropped them and serial checkout failed.
- Exchange settlement for walk-in sales: store-credit balances are
  customer-bound, so exchanges now settle as exchange credit against
  the replacement sale in the same transaction.
- Credit-limit check was unreachable for fully unpaid sales (no payment
  row triggers it); it now runs after totals are recalculated at
  completion.
- Invoice-discount tax base: the discount is allocated proportionally
  across lines before tax, in both the service and the POS preview
  (single `computeTotals` implementation).
- `RegisterService` imported `BranchAccess` from the wrong namespace.
- `returnSale`'s transaction closure was missing the `$fromExchange`
  capture (caught by the exchange test).
- POS preview totals duplicated service logic; now delegated to
  `SaleService::computeTotals`.

## 4. Isolation and access vectors (re-checked)

- Cross-tenant product use in checkout raises ModelNotFoundException;
  cross-tenant sale resolution raises ModelNotFoundException; the sales
  query for another tenant returns zero rows.
- Staff checkout at an unassigned branch raises AuthorizationException;
  staff sales lists are scoped to assigned branches.
- Discounts, partial payments and returns are rejected when their
  entitlements are disabled; completed sales cannot be edited through
  draft update.
- Negative stock: default disabled (oversell rejected); enabled allows
  plain-product oversell with negative balances recorded in movement
  history; batch-tracked and serial-tracked oversell still rejected.
- Setting changes (`pos.allow_negative_stock`,
  `pos.require_prescription_record`, receipt header/footer) are written
  through `SaleService::setSetting` with audit log entries.

## 5. MySQL 8 compatibility (static only — NOT live-verified)

Migrations use MySQL-compatible types; stock tables keep the
0-sentinel convention from Phase 3; `lockForUpdate` paths are used for
balance rows and reference sequences. No live MySQL 8 verification has
been performed; it remains a Phase 9 launch requirement. True parallel
concurrency is likewise unverified.

## 6. Remaining gaps and known bugs (honest list)

- True parallel concurrency and live MySQL 8 verification remain
  Phase 9 items, as in Phases 3–4.
- No payment gateway (manual records only). No receipt-printer hardware
  integration; printing uses the browser print dialog. No barcode label
  printing; barcode input is code search with Enter-to-add.
- Exchange credit above the replacement total is forfeited for walk-in
  sales (no customer account to hold it).
- Cancelling a paid sale reverses stock but does not auto-refund money;
  refunds go through the returns flow.
- Receipt settings cover header/footer text only. No sales PDF/Excel
  export; reports are on-screen only.
- Reference sequences derive from the max row id under a lock; the
  unique per-tenant constraint is the final guard against a race.
- Stock counts do not freeze a location during an open count (Phase 3
  limitation, unchanged).

## 7. Smoke test

`php artisan serve` (port 8127): `/` 200, `/login` 200,
`/app/pos`, `/app/sales`, `/app/customers`, `/app/registers`,
`/app/reports` all 302 to `/login` for guests (entitlement + auth
middleware intact). Routes: 84 total (79 after Phase 4 + 5 new).

## Commit

Phase 5 code commit: `1f430588aaf09d58f4e284f1c9a69c9eb4cfc83b`. The
docs commit holds this file and the updated ER diagram, architecture,
development log and README. Both pushed to `origin/main` and verified
with `git ls-remote origin HEAD` before the handover report.
