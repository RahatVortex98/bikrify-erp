# Bikrify ERP

**One Platform. Every Business. Complete Control.**

Multi-tenant, multi-industry ERP SaaS for Bangladesh (BDT, Asia/Dhaka, English/Bangla).
One shared codebase; each customer is an isolated tenant. Bikrify owns the platform
and manages subscriptions; customers buy access, not separate copies.

> **Status: Phase 3 complete (product catalog & inventory ledger).** Phases 4–9 are tracked in
> `DEVELOPMENT_LOG.md`. POS/sales, purchases, accounting, HR, pharmacy workflows
> and manufacturing are **not yet built** — nothing unfinished is presented as complete.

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
php artisan db:seed --force   # 8 industry profiles, 22 modules, 21 features, 4 packages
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
# 16 tests: registration, tenant isolation, entitlements, subscription
# lifecycle (grace/expiry, data preserved), payment approval, usage limits.
```

## Development phases

1. ✅ Architecture & foundation (this build)
2. ✅ SaaS platform: package editor, custom agreements, onboarding wizard, billing history
3. Shared retail: products, POS, sales, inventory, purchases, expenses, reports
4. Retail profiles: grocery, clothing, electronics, cosmetics
5. Pharmacy: batches, expiry, FEFO, prescriptions, pharmacy POS/reports
6. SME & wholesale: branches, transfers, wholesale pricing, credit
7. Accounting (double-entry) & HR/payroll, approvals
8. Manufacturing: BOM, production, quality, costing, maintenance
9. Production launch: security review, performance, backups, deployment

No legal, VAT or pharmacy compliance is claimed without professional review.
