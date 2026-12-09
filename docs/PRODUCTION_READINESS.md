# Production Readiness — Bikrify ERP (Phase 10)

Date: 2026-12-09. Status: **verification complete, founder review
pending. Production readiness is NOT declared by this document.**
Nothing here claims a capability that was not exercised. Every
criterion is marked VERIFIED, FAILED (fixed, with evidence), or
NOT VERIFIED. Unverifiable items are reported as NOT VERIFIED, not
fabricated.

## Environment

- PHP 8.3.6, Laravel 12.76.0, MySQL 8.0.46-0ubuntu0.24.04.6,
  Redis 7.0.15, nginx 1.24.0, Ubuntu 24.04 (sandbox verification
  host). See `docs/MYSQL8_VERIFICATION.md` for the full matrix.
- **Environment incident (2026-12-09 ~14:03 CST):** a VM/runtime
  restart wiped all apt-installed packages (PHP, MySQL, Redis,
  nginx). The home directory, project files, uncommitted Phase 10
  changes, and the MySQL data directory survived intact. The
  environment was rebuilt the same day (full `apt-get update` at
  ~25 kB/s through the proxy, two mirrors doubling the download,
  then reinstall). All six verification databases were intact. Two
  jobs interrupted mid-migration (single fiscal-year test;
  `bikrify_perf` seed) had unknown outcomes and were re-run rather
  than assumed. Lesson recorded for deployment: the production host
  must be provisioned from `docs/DEPLOYMENT.md` repeatably; nothing
  about the sandbox setup is persistent across VM replacement.

## Verification status

| Area | Status | Evidence |
|---|---|---|
| Real MySQL 8 environment | VERIFIED | `docs/MYSQL8_VERIFICATION.md` |
| Fresh migration / rollback / reapply / seeders | VERIFIED | 19 migrations, 0 failures, both primary + test DBs |
| Schema audit (tables/FKs/indexes/decimals/JSON) | VERIFIED | 113 tables, 343 FKs, 754 indexes, 135 decimals, 18 JSON |
| Full test suite on MySQL | VERIFIED | 292 passed, 13 skipped, 1297 assertions, 787s |
| Genuine concurrency (13 two-process races) | VERIFIED | `docs/CONCURRENCY_TESTING.md`; 13 passed, 82 assertions |
| Inventory/accounting reconciliation | VERIFIED | `bikrify:integrity-check` 14/14 on populated concurrency DB + restored DB |
| Security review | PARTIAL — see `docs/SECURITY_AUDIT.md` | Headers/sanitization/upload guards/password reset verified; CSP, pentest, dependency scan NOT VERIFIED |
| SaaS lifecycle | VERIFIED with a caveat | Tests below; email delivery NOT VERIFIED (mail unconfigured) |
| Performance (10k products / 50k movements) | VERIFIED at measured scale | See § Performance; larger targets NOT VERIFIED |
| Queues (database + Redis) | VERIFIED | Dispatch/process/retry/failed-job probes; scheduler registration |
| Monitoring / alerts | NOT VERIFIED | No monitoring stack in sandbox |
| Encrypted backup + genuine restore | VERIFIED locally | `docs/BACKUP_RESTORE.md`; off-server transfer NOT VERIFIED |
| Deployment / rollback procedure | PARTIAL | Docs + migration rollback verified; nginx/PHP-FPM/HTTPS/systemd/composer-clean-install NOT VERIFIED on a staging host |
| Password reset flow | VERIFIED (built in Phase 10) | 5 tests; delivery depends on mail config |

## Queues, scheduler, monitoring

Verified with probe jobs (`VerificationProbeJob`,
`VerificationFlakyJob`, `VerificationFailingJob`) against the
designated `bikrify_queue` database and Redis:

- Database queue: job dispatched, worker processed it, queue
  drained. Flaky job failed twice, retried, succeeded on the third
  attempt. Failing job recorded in `failed_jobs` with its message.
- Redis queue: dispatch/process verified after installing
  `php8.3-redis`; Redis cache put/get roundtrip verified.
- **Operational finding:** with `CACHE_STORE=database` and a missing
  `cache` table, `queue:work --once` silently skipped jobs (the
  worker's pause check swallowed the missing-table error into the
  log). After migrating the cache table, the queue worked. Rule for
  production: run migrations before starting workers on a fresh
  database, and monitor logs + failed jobs. Recorded in
  `docs/DEPLOYMENT.md`.
- Scheduler: `routes/console.php` registers daily
  `subscriptions:advance-expired`; `schedule:list` verified the
  entry. Actual scheduler execution over time, worker restarts,
  timeouts, and monitoring alerts were NOT VERIFIED.

## SaaS lifecycle

Covered by `EntitlementAndSubscriptionTest`,
`SubscriptionChangeTest`, `AgreementAndEntitlementTest`,
`OnboardingWizardTest`, `RegistrationTest`,
`AuditAndInvitationTest`, and the Phase 10
`SaasLifecycleVerificationTest` (3 tests), all passing in the MySQL
suite:

- Registration → tenant/owner/branch/trial creation; duplicate
  email / missing industry rejected.
- Manual payment → approval activates the subscription and syncs
  entitlements; billing history is tenant-scoped.
- Upgrade creates a pending payment/change request; approval applies
  the new plan; downgrade is blocked when usage exceeds the new
  limits; a tenant cannot cancel another tenant's request.
- Expiry → grace → expired preserves data; expired tenants are
  redirected to the billing notice.
- Disabled entitlements return 403 at the route layer
  (accounting/pharmacy/production) and are re-checked in services;
  suspension blocks the app and reactivation restores it with data
  preserved (verified for accounting/pharmacy module URLs).
- Custom agreements and manual entitlements can be granted and
  deactivated without destroying data.

Caveats: the lifecycle was verified test-by-test, not as one
continuous end-to-end narrative on MySQL; email verification and
invitation *delivery* were not verified (mail is unconfigured;
`MAIL_MAILER=log`). No payment gateway exists or is claimed
(manual verification only, as specified).

## Performance

Measured on `bikrify_perf` (MySQL 8, sandbox: 1.5 shared CPUs,
128 MB buffer pool — not production hardware; treat absolute times
as sandbox-relative, ratios as the signal). Dataset: 1 enterprise
tenant, 10,000 products, 10,000 stock balances, 50,000 stock
movements (bulk-inserted; rolled back after the probe).

| Operation | Time | Queries |
|---|---|---|
| Product list, page 1 (25) | 0.011s | 1 |
| Product search `LIKE %duct 499%` | 0.083s | 1 (tenant index; LIKE pattern itself unscannable — acceptable at this scale) |
| Stock valuation `SUM(quantity*average_cost)` | 0.031–0.079s | 1 |
| `InventoryService::valuation()` | 1.858s → **0.505s** after fix | 3 → 2 |
| `FinancialReportService::trialBalance()` | 0.086s | 3 (empty GL for the new tenant — no journal volume) |
| `ReportService::monthlySales()` | 0.014s | 2 (no sales in dataset) |
| Product CSV export, 10,000 rows | 3.289s | 21 (1.0 MB output) |
| Peak memory (whole probe) | 118 MB → 62 MB after fix | |

**Defect fixed (Medium, performance):** `valuation()` hydrated
every balance row with its product and grouped in PHP. Rewritten as
a SQL aggregation with the identical return shape; inventory tests
still pass (37 tests). The valuation report remains O(catalog size)
by design; pagination is a follow-up if catalogs approach 100k
products. `lowStock()` uses the same load-all pattern and is
recorded as an unmeasured same-class observation, not a verified
bottleneck.

**Not verified:** the larger suggested targets (10 tenants,
100 branches, 100k products, 500k movements, 100k sales, 50k
purchases, 10k employees/prescriptions/production orders),
dashboards/POS under load, Livewire round-trip latency, or queue
throughput. No scalability claim is made beyond the measured
dataset.

## Financial and inventory integrity

- `bikrify:integrity-check` (read-only; 14 checks: balance/movement
  agreement, no negative balances, balanced posted journals, no
  duplicate references, no cross-tenant movements, no orphans, no
  branch/tenant mismatches, no over-dispensing, production/rework/
  advance reconciliation) passes on the seeded primary DB, the
  restored DB, and the populated concurrency DB (which holds raced
  sales, receipts, transfers, completions, payroll, and
  dispensing). Row counts before/after the check are identical,
  proving read-only behaviour. The command never fixes
  discrepancies; it only reports them.
- Known pre-existing accounting sharp edges (unchanged in Phase 10,
  documented in `docs/ACCOUNTING.md` and
  `docs/VERIFICATION_PHASE9_ACCOUNTING_REVIEW.md`): sourceless
  actual manufacturing costs can enter allocation without a
  corresponding WIP debit; material returns are valued at current
  average cost; AP aging is goods-received basis vs the supplier
  operational PO-total basis (reconciled explicitly, not double
  counted). No reconciliation discrepancy was found during Phase 10
  verification; none was silently fixed.

## Defect register (Phase 10)

| ID | Severity | Defect | Disposition |
|---|---|---|---|
| F1 | High | Fiscal-year reopen always failed on MySQL (reversal before unlock) | Fixed; two-year test passes on MySQL + SQLite |
| F2 | Medium | SQLite duplicate fiscal years masked F1 (`=` vs `whereDate`) | Fixed; regression test added |
| C1 | High | Journal idempotency race → unhandled unique violation | Fixed (retry + replay) |
| C2 | High | Manufacturing/rework replay check outside transaction | Fixed (in-transaction re-check after lock) |
| C3 | High | Transfer approve/complete without row lock → double-move possible | Fixed (lock + re-check) |
| C4 | High | Purchase receiving unique-key race | Fixed (lock + retry + replay) |
| C5 | High | Sale payment idempotency key mismatch (`:pay:0` suffix) + deadlock | Fixed (suffixed key + lock + retry + replay) |
| C6 | High | Supplier payment deadlock on concurrent insert | Fixed (retry + replay) |
| S1 | High | No password reset/change existed | Built + tested (delivery needs mail config) |
| S2 | Medium | Uploads without size/type validation | Fixed (5 MiB caps; prescription allowlist) |
| S3/S4 | Low | Missing security headers; filename injection in downloads | Fixed + tested |
| P1 | Medium | `valuation()` load-all bottleneck | Fixed (SQL aggregation; 3.7× faster) |
| M1–M4 | Medium | Four MySQL migration incompatibilities (identifier length, SET NULL, rollback order) | Fixed; cycles verified |

## Outstanding risks and founder decisions

1. **Mail configuration** (High for launch): SMTP must be
   configured and delivery verified for invitations, verification,
   and password reset. Currently log driver.
2. **Production host + staging proof** (High): nginx/PHP-FPM/HTTPS,
   clean Composer install, asset build, systemd worker, scheduler
   execution, and rollback with production-like data are all
   unproven until a staging host exists.
3. **Off-server backups + monitoring/alerts** (High): configure and
   test transfer, retention automation, and error alerting; agree
   RPO 24h / RTO 4h targets (targets only, not tested).
4. **No Super Admin account** exists; the founder runs
   `php artisan bikrify:create-super-admin` with his email.
5. **Seeded package prices/limits unconfirmed** (Basic 999 / SME
   2499 / Professional 4999 / Enterprise 9999 BDT/month).
6. **Compliance:** no NBR/Mushak/VAT, pharmacy-regulatory, or
   statutory payroll compliance is claimed anywhere; tax rates and
   rules are configuration only.
7. **No payment gateway:** manual verification only; never claim
   gateway operation until configured and tested.
8. **Open security items** O1–O7 in `docs/SECURITY_AUDIT.md`
   (CSP, `expose_php`, registration throttle, CSRF/IDOR attack
   tests, HR/expense type allowlists, mail, `composer audit`).
9. **Bangla content** storage/retrieval not exercised with fixtures.
10. **VM replacement fragility:** apt-installed tooling does not
    survive runtime restarts in the sandbox; production provisioning
    must be repeatable from `docs/DEPLOYMENT.md`.

## Handover gate

Phase 10 stops here for the founder's review. Do not declare
Bikrify ERP production-ready until the founder accepts this report
and the High items above (mail, staging proof, off-server backup,
monitoring) are closed with evidence. Commit hashes and the final
suite result are in the handover report accompanying this document.
