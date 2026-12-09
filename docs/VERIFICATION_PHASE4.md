# Verification — Phase 4: Purchase & Supplier Management

Frozen evidence for the Phase 4 handover. Commit:
`39fc05c9e901b5cb73cd3a81296991c8ea2e4d07` (branch `main`, working tree
clean at commit time). Verified 2026-12-09 on the local sandbox
(PHP 8.3.6, Laravel 12.76, SQLite dev database).

## 0. Pre-conditions (user's four requirements)

1. Commits `6aa25fa` and `cb45fde` preserved: `git log` shows all four
   Phase 1–3 commits unrewritten; `git fetch` + `git branch -r
   --contains` confirms `origin/main` contains both commits.
2. GitHub push confirmed only after authorization: the user completed
   the official device flow (account RahatVortex98); push verified with
   `git ls-remote origin HEAD` = `cb45fde…`, matching local HEAD, before
   Phase 4 began. No push was claimed before authorization.
3. Remote contains the complete history: local and remote commit counts
   both 4, identical commit lists, HEAD hashes equal.
4. No credentials exposed: `git ls-files` shows no `.env`, database,
   key or token files; `git grep` for token/code patterns
   (`ghp_`, `github_pat_`, device codes, `APP_KEY=`) across tracked
   files returns nothing. The `gh` credential lives in the CLI's own
   config outside the repository and was never read, printed or copied.

## 1. Test evidence

Command: `php artisan test`

Result: **109 passed (433 assertions)** — 83 Phase 1–3 tests still
passing + 26 new Phase 4 tests (88 assertions):

- `PurchaseManagementTest` (16): supplier code auto-generation and
  case-insensitive uniqueness; PO totals (gross − discount + tax) and
  sequential references; duplicate-line / inactive-product / over-
  discount rejection; order/cancel/edit state rules; partial then full
  receipt with status transitions and weighted-average cost; batch
  creation linked to the supplier and expired-batch blocking; over-
  receipt blocking; receipt idempotency; serial receipt and return
  (serials marked `returned`); FEFO return allocation and over-return
  guards; payment due guard and idempotency; supplier ledger balance
  (opening + purchases − returns − payments); variant stock separation;
  audit log entries; supplier delete blocked with history.
- `PurchaseSecurityTest` (10): cross-tenant PO/supplier invisibility
  (service 404 + HTTP pages show no foreign data); same supplier code
  allowed across tenants; staff blocked from PO creation and goods
  receipt in unassigned branches (and allowed in assigned ones);
  purchase list scoped to assigned branches; disabled `purchases`
  module blocks the service and returns 403 on the route; guests
  redirected to `/login`; Livewire PO creation; Livewire branch
  enforcement; Livewire supplier creation.

## 2. Migration verification

- `php artisan migrate` runs migration
  `2026_12_09_000301_create_phase4_purchases` (suppliers extension +
  7 new tables: purchases, purchase_items, purchase_receipts,
  purchase_receipt_items, purchase_returns, purchase_return_items,
  purchase_payments).
- Rollback verified: `migrate:rollback --step=1` then `migrate` then
  `migrate:fresh --seed --force` all succeed; full suite re-passes
  (109 tests) afterwards. The `down()` drops the suppliers unique
  index before its column (SQLite rebuild rule, same lesson as
  Phase 3).

## 3. Findings fixed during Phase 4

1. **Idempotency after status change.** Receipt/return/payment
   idempotency lookups originally ran after the status gate, so a
   retried submission on a completed order errored instead of
   returning the original record. The lookups now run before the
   status gates in all three methods; the unique DB constraints
   remain the final guard.
2. **Livewire error key.** Branch authorization failures in
   `PurchaseManager` surfaced under a generic key; they now surface
   under `branch_id`, matching the `StockOperations` pattern.
3. **Test import.** A test referenced `PurchaseReceipt::class`
   without importing it, resolving to the test namespace.

## 4. Isolation and access vectors (re-checked)

- **IDOR:** every Phase 4 lookup is tenant-scoped (`where tenant_id`)
  or branch-scoped via `BranchAccess`; foreign IDs 404 (tested for
  purchases and suppliers). No service reads `tenant_id` from request
  input; `TenantContext` resolves from the authenticated user only.
- **Branch scoping:** `BranchAccess` is called on PO create/update,
  order, cancel, delete, receive, return and (when given) payment
  branch. The purchase list query restricts staff to
  `accessibleBranchIds()`; owners/admins see all tenant branches.
- **Entitlements:** `purchases`/`suppliers` modules gated in routes
  (`entitled:module,…`) AND in `PurchaseService`/`SupplierService`
  (`moduleEnabled` checks). A tenant with the module disabled gets
  `AuthorizationException` from the service and 403 from the route.
- **Ledger integrity:** receipts and returns write stock movements
  and purchase records in one transaction, with the receipt/return
  as the movement `reference_type`/`reference_id`. Supplier balances
  are computed, never stored. `paid_amount`/`returned_total` are
  recomputed from payments/returns.
- **Audit:** `supplier.*` and `purchase.*` actions logged with actor,
  tenant, record and before/after summaries; no passwords or tokens.
- **Exports/files:** no new exports or uploads in Phase 4.

## 5. MySQL 8 compatibility (static only — NOT live-verified)

Migration uses only `id, string, text, integer, unsignedInteger,
unsignedBigInteger, boolean, decimal, date, timestamp, json, foreignId`.
No `enum`, `jsonb`, `uuid`, raw SQL, `change()` or `renameColumn`.
**Live MySQL 8 verification has still not been performed** (no server
in the sandbox) and remains a Phase 9 launch requirement. SQLite
behavior is not claimed as MySQL proof.

## 6. Remaining gaps and known bugs (honest list)

- Purchase orders are single-location (one branch/warehouse per order).
- Supplier advance payments not linked to an order are not supported.
- The seeded `purchases.approvals` feature is not yet enforced.
- No supplier statement PDF/Excel export; ledger is on-screen only.
- No landed-cost/freight allocation to received stock cost.
- Reference sequences derive from max row id under a lock; the unique
  per-tenant constraint is the final race guard.
- True parallel concurrency not tested; live MySQL 8 verification not
  performed (Phase 9).
- Seeded package prices/limits remain unconfirmed editable defaults.
- No Super Admin account created yet; mail (`MAIL_*`) unconfigured;
  manual payments only; no compliance claims made.

## 7. Smoke test

Development server on port 8126: `/` → 200, `/login` → 200,
`/app/purchases` and `/app/suppliers` → 302 to `/login` for guests.
Authenticated rendering is covered by Livewire feature tests.
