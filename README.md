# Bikrify ERP

**One Platform. Every Business. Complete Control.**

Multi-tenant, multi-industry ERP SaaS for Bangladesh (BDT, Asia/Dhaka, English/Bangla).
One shared codebase; each customer is an isolated tenant. Bikrify owns the platform
and manages subscriptions; customers buy access, not separate copies.

> **Status: Phases 1–9 complete and accepted; Phase 10 (production
> readiness verification) complete and awaiting founder review — see
> `docs/PRODUCTION_READINESS.md`. Live MySQL 8 verification, genuine
> concurrency testing, security review, backup/restore, and
> reconciliation are done in the sandbox; production readiness is
> NOT declared until mail, staging, off-server backup, and monitoring
> are proven. Local dev historically used SQLite; Phase 10 ran the
> full suite against real MySQL 8.0.46 (see
> `docs/MYSQL8_VERIFICATION.md`).

## Stack (as specified — Laravel 13 NOT used)

PHP 8.3 · Laravel 12.76 · MySQL 8 (production) · Livewire 3 · Tailwind CSS 4 · Alpine.js · Vite

**Local dev in this sandbox:** SQLite (no MySQL server here, low free RAM).
Migrations use MySQL-compatible types; switch with `DB_CONNECTION=mysql` in `.env`.
See `docs/PRODUCTION.md` and `docs/ARCHITECTURE.md` for the full reasoning.

## Quick start

```bash
# PHP 8.3 + extensions (Ubuntu 24.04): php8.3-cli, mbstring, xml, curl, zip,
# sqlite3, mysql, bcmath, intl, gd. Composer via the verified official installer.
composer install
npm install && npm run build
cp .env.example .env && php artisan key:generate
php artisan migrate --force
php artisan db:seed --force   # 8 industry profiles, 22 modules, 21 features, 4 packages, 39 permissions
php artisan bikrify:create-super-admin --email=you@example.com
php artisan serve
```

Open http://127.0.0.1:8000 — register a workspace (trial starts automatically),
or log in as Super Admin at `/admin/dashboard`.

## Architecture

- **Tenancy:** `tenant_id` on every tenant-owned table; `BelongsToTenant` global
  scope + `TenantContext` resolved only from the authenticated user. Never from
  client input. See `app/Support/Tenancy/`.
- **Entitlements:** single engine — `EntitlementService`. Plans grant modules/
  features via `plan_modules`/`plan_features`; effective grants live in
  `tenant_entitlements`. No hardcoded package checks in controllers/views.
- **Subscriptions:** trial → pending_payment → active → grace → expired /
  suspended / cancelled, with full history. Manual payment verification
  (bKash/Nagad/bank/cash). No gateway is claimed until configured and tested.
- **Services over fat controllers:** `TenantService`, `SubscriptionService`,
  `EntitlementService`, `AuditService` hold business rules.
- **Docs:** `docs/ARCHITECTURE.md`, `docs/ER_DIAGRAM.md`, `docs/SEED_DATA.md`,
  `docs/PRODUCTION.md`.

## Tests

```bash
php artisan test
# 274 tests (1226 assertions): tenancy, entitlements, subscriptions, catalog,
# inventory, purchases, sales/POS, accounting (engine, integrations,
# reports, security), the Phase 6 accounting review corrections
# (return VAT, supplier reconciliation, year-end closing, branch
# balance sheets, postable accounts, tenant initialization),
# HR & payroll (structures, attendance, leave, advances, snapshotted
# payroll runs, supplementary corrections, payslip access control),
# pharmacy (medicine metadata, batches/FEFO/quarantine/recalls,
# prescriptions, transactional dispensing, isolation), and
# manufacturing (BOMs, plans/MRP, orders, issues, completions, QC,
# rework, scrap, costing, variance, corrections, isolation), plus
# the Phase 9 accounting review (partial-completion costing, WIP
# reconciliation, rework caps, cancellation and scrap rules).
# See docs/VERIFICATION_PHASE6.md, docs/VERIFICATION_PHASE6_REVIEW.md,
# docs/VERIFICATION_PHASE7.md, docs/VERIFICATION_PHASE8.md and
# docs/VERIFICATION_PHASE9.md.
```

## Development phases

1. ✅ Architecture & foundation
2. ✅ SaaS platform: package editor, custom agreements, onboarding wizard, billing history
3. ✅ Product catalog & inventory ledger (FEFO, batches, serials, reservations)
4. ✅ Purchase & supplier management (goods receipt, returns, payments)
5. ✅ Sales management & point of sale (invoices, split payments, returns, registers)
6. ✅ Accounting & financial management (double-entry GL, automatic posting, AR/AP, cash & bank, expenses, financial reports) — see `docs/ACCOUNTING.md`
7. ✅ HR & payroll (employees, attendance, leave, salary structures, advances, snapshotted payroll runs, supplementary corrections, accounting integration) — see `docs/HR_PAYROLL.md`
8. ✅ Pharmacy management (medicine catalog, batches/FEFO/quarantine, prescriptions, dispensing, recalls, pharmacy reports) — see `docs/PHARMACY.md`
9. ✅ Manufacturing management (BOM versioning, plans/MRP, production orders, material issues, completions, QC/rework/scrap, costing and variance, WIP accounting) — see `docs/MANUFACTURING.md`
10. Production readiness: live MySQL 8 verification, concurrency testing, security audit, backups, deployment (Phase 10) — starts only after Phase 9 approval

No legal, VAT or pharmacy compliance is claimed without professional review.
