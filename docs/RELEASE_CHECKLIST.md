# Release Checklist — Bikrify ERP

Phase 10 verification is complete; this checklist gates the first
production launch. Nothing is checked off on the basis of this
document alone — each item needs evidence or a founder decision
recorded beside it.

## Code and verification (implementer — done in Phase 10)

- [x] Full test suite passes on real MySQL 8: 292 passed, 13 skipped
      (concurrency suite, run separately), 1297 assertions.
- [x] Genuine concurrency: 13 two-process races pass on MySQL
      (`docs/CONCURRENCY_TESTING.md`).
- [x] Fresh migration + rollback + reapply verified on MySQL
      (19 migrations, 0 failures).
- [x] Schema audit against live MySQL (113 tables, 343 FKs,
      754 indexes, 135 decimals, 18 JSON).
- [x] Integrity check 14/14 on populated + restored databases;
      command proven read-only.
- [x] Security headers + download sanitization tested over real HTTP.
- [x] Upload guards (size/type) + password reset flow built and tested.
- [x] Encrypted backup + genuine restore to a separate database
      verified locally (checksums, row counts, integrity check).
- [x] Queue dispatch/process/retry/failed-job verified on database
      and Redis drivers; scheduler registration verified.
- [x] Performance measured at 10k products / 50k movements;
      `valuation()` bottleneck fixed (see `docs/PRODUCTION_READINESS.md`).
- [x] Phase 10 docs written: `PRODUCTION_READINESS.md`,
      `MYSQL8_VERIFICATION.md`, `CONCURRENCY_TESTING.md`,
      `SECURITY_AUDIT.md`, `BACKUP_RESTORE.md`, `DEPLOYMENT.md`,
      this checklist.
- [x] No secrets, credentials, tokens, `.env`, dumps, or customer
      data committed (verify with the pre-push audit in § Pre-push).
- [x] Code and documentation committed separately where practical;
      remote HEAD matches local HEAD (verify at push time).

## Founder decisions and setup (before launch)

- [ ] Mail (SMTP) configured; invitation, verification, and password
      reset delivery verified end-to-end. _Owner: founder._
- [ ] Super Admin account created with the founder's email
      (`php artisan bikrify:create-super-admin`). _Owner: founder._
- [ ] Seeded package prices/limits confirmed (999 / 2499 / 4999 /
      9999 BDT/month) or corrected in seed data. _Owner: founder._
- [ ] Production host chosen; staging host provisioned from
      `docs/DEPLOYMENT.md` and proven: nginx + PHP-FPM + HTTPS,
      clean `composer install`, asset build, systemd worker,
      scheduler execution, `expose_php=Off`. _Owner: founder._
- [ ] Off-server encrypted backup transfer configured and restore
      tested from the off-server copy; retention automation running;
      RPO/RTO agreed. _Owner: founder._
- [ ] Monitoring + error alerts configured and tested (queue depth,
      failed jobs, disk, MySQL, 5xx rate). _Owner: founder._
- [ ] Rollback rehearsed on staging with production-like data.
      _Owner: founder + implementer._
- [ ] Registration throttle added; CSP evaluated; `composer audit`
      run clean on the production host. _Owner: implementer, founder
      to accept residual items O1–O7 in `docs/SECURITY_AUDIT.md`.
- [ ] No compliance claims (VAT/NBR, pharmacy, payroll) made in any
      customer-facing material without professional validation.
      _Owner: founder._

## Launch day

- [ ] Fresh backup taken and restore-verified immediately before
      the deploy window.
- [ ] Deploy from a tagged commit; record the commit hash and
      migration output in the deployment log.
- [ ] Smoke checks: `/up`, login, password reset request (log
      driver off), one POS sale on a test tenant, one report,
      `bikrify:integrity-check` clean.
- [ ] Queue worker + scheduler running; failed-job queue empty.
- [ ] Rollback plan briefed: previous commit + pre-deploy backup.

## Pre-push audit (run before every push)

```bash
git status --short
git log --oneline -3
git check-ignore .env || echo ".env is NOT ignored — stop"
grep -r "bikrify-local-verify\|APP_KEY=base64" --exclude-dir=vendor --exclude-dir=node_modules . | grep -v Binary || true
git ls-files | grep -E "\.env$|\.sqlite$|backup|\.sql$" || echo "no tracked secrets/dumps"
```
