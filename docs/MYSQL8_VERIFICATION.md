# MySQL 8 Verification — Bikrify ERP (Phase 10)

Date: 2026-12-09. Verification host: Ubuntu 24.04 sandbox VM.
Nothing in this document is based on SQLite compatibility or static
inspection. SQLite results are reported separately and never
substituted for MySQL evidence.

## Environment (verified)

| Component | Version / setting |
|---|---|
| MySQL Server | 8.0.46-0ubuntu0.24.04.6 (Linux x86_64) |
| PHP | 8.3.6 (CLI + FPM), extensions incl. bcmath, pdo_mysql, redis (phpredis via `php8.3-redis`) |
| Laravel | 12.76.0 · Livewire 3 · Tailwind 4 |
| Redis | 7.0.15 |
| nginx | 1.24.0 |
| Charset / collation | `utf8mb4` / `utf8mb4_unicode_ci` |
| Time zone | `+06:00` (Asia/Dhaka), set with `SET GLOBAL time_zone='+06:00'` after each server start |
| Isolation | `REPEATABLE-READ` (MySQL default) |
| InnoDB buffer pool | 134,217,728 bytes (128 MB — sandbox limit, not a production recommendation) |
| Connection | `127.0.0.1:3307`, socket `~/workspace/mysql-data/mysql.sock`, data dir `~/workspace/mysql-data` |

Designated databases: `bikrify_mysql` (primary verification),
`bikrify_test` (fresh migration/rollback + full suite),
`bikrify_restore` (restore target), `bikrify_queue` (queue),
`bikrify_concurrency` (genuine concurrency), `bikrify_perf`
(performance). A least-privilege local user has access only to these
databases. No production database exists; no production data was used.

## Fresh migration, rollback, reapply — VERIFIED

Four MySQL incompatibilities were found by the first fresh migration
and fixed (code changes, not test changes):

1. **Identifier too long (1059).** Unique index name
   `customer_product_prices_tenant_id_customer_id_product_id_variant_id_unique`
   exceeded MySQL's 64-character limit. Fixed with explicit short name
   `cpp_tenant_customer_product_variant` in migration `000401`.
2. **Identifier too long (1059).** Index
   `cash_bank_transactions_tenant_id_cash_bank_account_id_transaction_date_index`.
   Fixed with explicit name `cbt_account_date_idx` in `000501`.
3. **SET NULL on NOT NULL columns (1830).** `expenses.branch_id` and
   `expenses.expense_category_id` used `nullOnDelete()` without
   `nullable()`. Fixed by making both nullable; application validation
   still requires them where applicable.
4. **Rollback FK drop order (1828 / 1553).** Phase 5 `down()` dropped
   columns before their FK constraints; Phase 1/RBAC `down()` dropped
   an index still backing a foreign key. Fixed by dropping FKs first,
   then indexes, then columns.

Verified cycles after the fixes (all exit 0, 0 failed migrations):

- `bikrify_mysql`: `migrate:fresh --seed`, then full
  `migrate:reset` (rolled back to 1 table) → `migrate` → `db:seed`:
  39 permissions, 4 subscription plans. Single-step rollback/reapply
  of migration `000802` also verified.
- `bikrify_test`: `migrate:fresh --seed` → `migrate:reset` (0
  FAIL/SQLSTATE lines) → `migrate` → `db:seed`; `migrate:status`
  showed **19 migrations Ran, 0 pending**.
- Migration count: **19**. Failed migrations after fixes: **0**.

Seeders verified: 4 subscription plans, 8 industry profiles,
22 modules, 21 features, 39 permissions.

## Schema audit (actual MySQL schema, `bikrify_mysql`) — VERIFIED

| Measure | Value |
|---|---|
| Tables | 113, all InnoDB |
| Foreign keys | 343 |
| Indexes | 754 |
| Longest index name | 63 characters (under the 64 limit) |
| Decimal columns | 135 |
| JSON columns | 18 |
| Unique constraints | 73 |
| Tables without a primary key | 0 |
| FK delete rules | 219 CASCADE, 121 SET NULL, remainder other rules |

Sample precision checks: `journal_lines.debit/credit`
`decimal(15,2)`; sales money columns `decimal(15,2)`; quantities
`decimal(15,4)`. JSON columns verified present in seeded industry
profiles. Existing-tenant initialization
(`bikrify:init-accounting`) is exercised by the accounting test
suite, which passed on MySQL (see below); no separate MySQL-only
initialization run was performed beyond the suite.

## Full test suite on MySQL — VERIFIED

```
Tests:    13 skipped, 292 passed (1297 assertions)
Duration: 787.03s
```

The 13 skipped tests are the genuine-concurrency suite, which runs
only with `CONCURRENCY_MYSQL=1` (see `docs/CONCURRENCY_TESTING.md`,
where all 13 pass separately: 82 assertions). The suite was run with
shell MySQL environment overrides against `bikrify_test`; the
`phpunit.xml` SQLite defaults were overridden, confirmed by the
migration-dominated runtime versus seconds on SQLite.

One suite failure occurred during verification and was fixed, not
waived: `AccountingReviewTest::test_two_year_closing_carries_profit_
then_loss_to_retained_earnings` initially failed on MySQL with a
duplicate fiscal-year error. Root cause was two defects, both fixed
and regression-tested:

- **Reopen ordering (High):** `AccountingService::reopenFiscalYear`
  reversed the closing journal *before* unlocking the year's
  periods, so the reversal (dated today, inside the closed year)
  was rejected as posting into a locked period. Reopening a closed
  year therefore always failed on MySQL. Fixed: unlock periods
  first, inside the same transaction, then reverse.
- **SQLite-masked duplicate fiscal years (Medium):** date-cast
  attributes are stored with a time component on SQLite, so bare
  `=` date lookups missed existing rows and `ensureFiscalYear` /
  `createFiscalYear` created duplicate fiscal years whose open
  periods masked the reopen defect on SQLite. Fixed with
  `whereDate` lookups in `ensureFiscalYear`, `createFiscalYear`,
  and the test. A regression test
  (`test_ensure_fiscal_year_is_idempotent_and_rejects_duplicate_start_date`)
  now asserts single-FY idempotence on both drivers.

Both the two-year test and the new test pass on MySQL and SQLite
with identical state (2 fiscal years, 1 December period, locked
before reopen).

## Transaction isolation and row locking — VERIFIED

Proven by the genuine concurrency suite (13 two-process races),
not by inspection: row locks serialize competing checkouts,
completions, approvals, payments, transfers, and dispensing; unique
idempotency indexes backstop the replay checks. See
`docs/CONCURRENCY_TESTING.md` for the races and the six defects
fixed there.

## Date, timezone, collation — VERIFIED with a caveat

- Server time zone `+06:00` verified via `SELECT @@global.time_zone`.
- Fiscal-year/period date arithmetic verified through the two-year
  closing tests on MySQL (closing dates, retained-earnings carry,
  reopen/re-close).
- Collation `utf8mb4_unicode_ci` verified on the server and schema.
- Caveat: Bangla text storage/retrieval was not exercised with
  Bangla-language fixtures in this phase; `utf8mb4` supports it,
  but no Bangla content test exists. Recorded as an open item in
  `docs/PRODUCTION_READINESS.md`.

## Not verified

- Behaviour under MySQL Group Replication / read replicas (single
  instance only).
- Performance under production-sized buffer pools and hardware (see
  `docs/PRODUCTION_READINESS.md` § Performance; sandbox limits
  apply).
- A clean `composer install` on a fresh host (vendor/ persisted in
  the sandbox home directory; Composer itself was not present on the
  verification host after the VM restart — see
  `docs/PRODUCTION_READINESS.md` § Environment incident).
