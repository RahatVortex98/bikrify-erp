# Concurrency Testing — Bikrify ERP (Phase 10)

Date: 2026-12-09. Environment: real MySQL 8.0.46 (Ubuntu 24.04),
`127.0.0.1:3307`, database `bikrify_concurrency` (designated, seeded
with `PlatformSeeder`), PHP 8.3.6, Laravel 12.76.0. Isolation:
`REPEATABLE-READ` (MySQL default). Nothing in this document is based on
SQLite: SQLite has no row locking and masked two of the defects below.

## Method

`tests/Feature/ConcurrencyTest.php` + `tests/Concurrency/worker.php`.
Each test commits its setup data, then spawns **two separate OS
processes** behind a file barrier. Each worker bootstraps Laravel with
its own MySQL connection, waits for the `go` file, executes exactly one
contended operation, and writes a JSON result. The parent asserts the
final database state (balances, counts, statuses) — not just that no
exception was thrown. The suite runs only when
`CONCURRENCY_MYSQL=1` and the connection is MySQL; otherwise the tests
skip (8 skipped in the regular suite run).

```bash
CONCURRENCY_MYSQL=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 \
  DB_DATABASE=bikrify_concurrency DB_USERNAME=bikrify \
  DB_PASSWORD='...' php artisan test --filter=ConcurrencyTest
```

## Results — VERIFIED

13 tests, 82 assertions, all passing (2026-12-09, after the fixes in
§ Defects found):

| # | Race | Guarantee proven |
|---|---|---|
| 1 | Two cashiers, last 5 units, both checkout 5 | Exactly 1 completed sale; balance 0; no negative stock |
| 2 | Duplicate journal posting, same idempotency key | Exactly 1 journal entry; loser receives the original as a replay |
| 3 | Duplicate production completion, same key | 1 completion; produced 10; FG balance 10 |
| 4 | Duplicate material issue, same key | Wood 30 → 18; exactly 1 material issue |
| 5 | Prescription final 10 units, two dispenses | Exactly 1 succeeds; dispensed 10; stock 90; no over-dispensing |
| 6 | Duplicate payroll approval | Exactly 1 posted payroll journal; run approved; approval is idempotent |
| 7 | Duplicate supplier payment, same key | Exactly 1 payment record |
| 8 | Batch allocation, one batch of 5, two checkouts | Exactly 1 sale; batch balance 0; no double allocation (FEFO) |
| 9 | Duplicate transfer completion | Source 10 → 6, destination 0 → 4; exactly 1 transfer_out + 1 transfer_in |
| 10 | Duplicate purchase receiving, same key | Exactly 1 receipt; stock 10 |
| 11 | Duplicate customer payment, same key | Exactly 1 sale payment |
| 12 | Duplicate payroll payment | Approval journal + exactly 1 payment journal; run paid |
| 13 | Duplicate rework recovery, same key | Exactly 1 recovery completion; no over-recovery |

Mechanisms that held: `lockForUpdate` row locks on orders, runs,
transfers and balances; FEFO batch allocation inside the checkout
transaction; unique `(tenant_id, idempotency_key)` indexes as the
backstop; `REPEATABLE-READ` snapshots plus in-transaction replay
re-checks after the lock.

## Defects found and fixed (all High)

These were found only by running two real processes. Sequential tests
passed before the fixes; the defects are real and were fixed in
Phase 10 working-tree changes (see git log):

1. **Journal unique-key race** (`JournalService::postOnce`): the
   replay SELECT ran before the competing transaction committed, so
   both inserted and the loser crashed with
   `UniqueConstraintViolationException`. Fix: 3-attempt transaction
   (Laravel retries deadlock victims) + catch the unique violation
   and return the existing entry as the replay.
2. **Replay check outside the transaction** (`ManufacturingService::
   completeProduction`, `issueMaterial`; `QualityService::
   completeRework`): the pre-transaction idempotency check missed
   uncommitted winners, so the loser failed a status/quantity gate
   instead of replaying. Fix: re-check inside the transaction, after
   acquiring the row lock.
3. **Transfer completion/approval without a row lock**
   (`InventoryService::completeTransfer`, `approveTransfer`): the
   status gate ran outside the transaction, so two concurrent
   completions could both post the transfer legs and move stock
   twice. Fix: `lockForUpdate` + status re-check inside the
   transaction; completing an already-completed transfer returns it.
4. **Purchase receiving unique-key race**
   (`PurchaseService::receivePurchase`): same shape as (1). Fix:
   purchase row lock before the in-transaction re-check, 3 attempts,
   unique-violation catch → replay.
5. **Supplier payment deadlock** (`PurchaseService::recordPayment`):
   concurrent inserts deadlocked (MySQL 1213). Fix: 3 attempts +
   unique-violation catch → replay. The in-transaction re-check
   already existed.
6. **Customer payment idempotency key mismatch**
   (`SaleService::recordPayment`): the re-check queried the bare
   idempotency key, but `applyPayments` stores `key:pay:0`, so the
   check could never match; concurrent payments deadlocked on the
   unique index. Fix: check the stored suffixed key (pre- and
   in-transaction), lock the sale row, 3 attempts, unique-violation
   catch → replay.

`PayrollService::approveRun` / `payRun` were already structurally
safe (row lock + re-check + idempotent return); the payroll tests
were corrected to assert that behaviour instead of demanding that
exactly one of two concurrent approvals "win".

## Not verified

- Contention beyond two simultaneous actors (e.g. 10 cashiers) was
  not measured; the two-actor race proves the locking/idempotency
  mechanism, not throughput under load.
- No load/stress test was run. See `docs/PRODUCTION_READINESS.md`
  for the performance evidence that does exist.
- Warehouse transfer *approval* racing was fixed by code inspection
  of the same defect class; no dedicated approval race test exists.
  Completion racing is tested (test 9).
