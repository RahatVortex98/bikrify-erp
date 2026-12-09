# Bikrify ERP — Development Log

Maintained at the end of every phase. Nothing is marked complete without a passing test or a verified manual check.

## Environment inspection — 2026-12-09 (Phase 1, step 1)
- OS: Ubuntu 24.04.5 LTS, 4 CPU, 7.8 GB RAM (~550 MB free at start), 149 GB free disk.
- PHP: **not installed** initially. Composer: not installed. MySQL client/server: not installed.
- Node.js v24.22.1 / npm 10.9.4, Python 3.12, SQLite 3.45, Git 2.43 — present.
- No existing Bikrify project found in `~/workspace` — clean build.
- Action: `apt-get update` + install `php8.3` + extensions + Composer via official installer.
  Ubuntu 24.04 ships PHP 8.3, which satisfies Laravel 12 (requires PHP ^8.2).
  Laravel 13 is NOT used (founder approval required; also Laravel 12 is the specified version).
- Local-dev DB decision: SQLite for Phase 1 in this sandbox (no MySQL server, low free RAM).
  Migrations stay MySQL-compatible. Production target remains MySQL 8 — see `docs/PRODUCTION.md`.

## Phase 1 — Architecture & foundation
Status: COMPLETE 2026-12-09 (verified this turn)

### Environment (verified)
- PHP 8.3.6 installed via apt (Ubuntu 24.04, slimmed sources: single mirror,
  main/restricted/universe only — full update stalled before this).
- Composer 2.11.3 installed via official installer, SHA384 verified.
- Laravel 12.76.0, Livewire 3, Tailwind 4 + Vite build OK.
- MySQL: NOT available in sandbox -> SQLite for local dev only; migrations are
  MySQL-compatible. Production target stays MySQL 8 (see docs/PRODUCTION.md).

### Completed
- [x] Tenancy: TenantContext, TenantScope, BelongsToTenant; ResolveTenant resolves
  ONLY from authenticated user; static-context leak fixed.
- [x] Migrations (5 files): tenants/industry_profiles, plans/registries,
  users+RBAC+branches/warehouses, subscriptions/payments/history/entitlements/
  usage/agreements/audit, catalog shells. Fixed: registry tables renamed to
  plural module_registries/feature_registries to match Eloquent conventions.
- [x] Services: TenantService (atomic registration), SubscriptionService
  (trial/payment approval/grace->expired scheduler), EntitlementService (single
  engine), AuditService.
- [x] Middleware: tenant, platform.admin, subscription.usable, entitled.
- [x] Seeders: 8 industry profiles, 22 modules, 21 features, 4 packages
  (Basic 999, SME 2499, Professional 4999, Enterprise 9999 BDT/mo), 12 permissions.
  Idempotent. No demo tenants/transactions.
- [x] Auth: registration (tenant+owner+branch+warehouse+trial, transactional),
  login/logout, email verification, throttling. Super Admin via
  bikrify:create-super-admin (no committed default password).
- [x] Public site: home, features, industries, solutions, pricing, about,
  contact/demo, privacy, terms. No invented testimonials/logos/stats.
- [x] Super Admin dashboard with REAL DB values; business list/filter/detail,
  payment review, package catalogue view. Package editor + custom agreements = Phase 2.
- [x] Tenant dashboard with REAL KPIs; dynamic navigation from entitlements;
  billing notice + manual payment submission.
- [x] Scheduler: daily subscription advance (grace/expiry).
- [x] Docs: ARCHITECTURE.md, ER_DIAGRAM.md, SEED_DATA.md, PRODUCTION.md, README.md.

### Commands executed
- apt-get update (slimmed sources) + PHP 8.3 install; Composer installer (hash-verified)
- composer create-project laravel/laravel:^12.0 -> 12.76.0; composer require livewire/livewire:^3.0
- php artisan migrate, db:seed, npm install && npm run build, php artisan test
- Live smoke: php artisan serve on :8123 — /, /pricing, /register, /login,
  /features, /industries, /about, /privacy, /terms all 200; /admin + /app redirect guests to /login.

### Test results
- php artisan test: 16 passed (54 assertions) — registration, tenant isolation,
  entitlements per package, payment approval, grace->expired with data preserved,
  usage limits. Failures found & fixed: singular registry tables; TenantContext
  leaking across tests; missing Vite manifest; ExampleTest needing seeded DB.

### Known limitations (Phase 1 — honest)
- POS, stock movements, purchases, accounting, HR, pharmacy FEFO, manufacturing:
  NOT built (Phases 3-8). No fake buttons; dashboard states this plainly.
- Package editor, custom-agreement UI, onboarding wizard: Phase 2.
- Email delivery needs MAIL_* configured (log driver locally).
- System packages installed via apt live outside ~ and will not survive a VM
  replacement; reinstall steps are in README/docs.

### Next steps (Phase 2)
Package editor + custom agreements + onboarding wizard + registry UI + tenant
payment history view. Then Phase 3 retail foundation.


## Phases 2–9
Not started. See prompt §§46. Each phase gets its own log entry with files,
migrations, commands, test results, limitations, next steps.
