# Verification — Phase 1 (frozen 2026-12-09, re-verified before Phase 2)

Re-verified on a fresh VM boot: system PHP/Composer had to be reinstalled
(PHP 8.3.6, Composer hash-verified, Laravel 12.76.0). Project files, vendor/,
node_modules/ and the built Vite manifest persisted in `~`; git status was clean.

## Git

- HEAD commit: `469587ff1649a011ff68a1e955bab8d291f6de98`
  ("Phase 1: multi-tenant foundation, entitlements, subscriptions, public site,
  Super Admin (16 tests passing)"), branch `master`, status clean before Phase 2.

## Inventory (counted 2026-12-09)

- Migrations: 8 files (3 Laravel defaults + 5 Bikrify).
- Models: 23. Controllers: 7. Middleware: 4. Services: 4.
  Tenancy support: `TenantContext`, `TenantScope`, `BelongsToTenant`.
- Tests: 5 files (4 Feature + 1 Unit). Blade views: 24.
- Routes: 36 (incl. Livewire asset/update routes and framework `storage.local`/`up`).

## Tests — actual command and output

Command: `php artisan test`
Result: **16 passed (54 assertions)** in 2.86s — Unit Example, EntitlementAndSubscription
(5), Example, Registration (3), TenantIsolation (4). Re-run immediately before
Phase 2 with identical results. Rollback test also passed: `migrate:rollback`
rolled back all 8 migrations, `migrate` + `db:seed` restored 4 plans / 8 profiles.

## Placeholder / mock / hardcoded audit

`grep -ri TODO|FIXME|fake|mock|lorem` over app/routes/resources/database/tests
found exactly one match: a comment in AdminDashboardController stating figures
are real database values. No fake buttons, no mock workflows, no demo data seeded.
Honestly incomplete (labelled in code/views, not hidden):

- Product/Customer/Supplier/Sale are Phase 1 shells; full catalog, POS, stock
  movements, ledgers are Phase 3.
- Package editing UI, custom-agreement UI, onboarding wizard: Phase 2 (built now).
- Demo requests: validated and confirmed, but NOT persisted (fixed in Phase 2
  with a `demo_requests` table + admin listing).
- No exports, no queued jobs (scheduler only), no file uploads in Phase 1.

## Tenant isolation — what was verified, and the gaps found

Verified by test + code inspection:

- `TenantScope` hides other tenants' rows (test: Tenant A sees only A's products).
- `BelongsToTenant` auto-fills `tenant_id` from context on create (tested).
- `ResolveTenant` resolves ONLY from the authenticated user; no controller or
  service reads `tenant_id`/`role`/`is_platform_admin` from request input (grep).
- No `withoutGlobalScope` call exists in app code (only a doc comment).
- All `DB::table()` queries in tenant code carry explicit `tenant_id` filters;
  the one platform query (industry distribution) sits behind `platform.admin`.
- Tenant users get 403 on `/admin/*`; platform admins get 403 on `/app/dashboard`
  (both tested). Registration hardcodes `role=owner`, `is_platform_admin=false`
  is the model default and is never mass-assigned from input.

Potential access vectors (assessed honestly):

1. **Route-model binding / IDOR:** Phase 1 tenant routes take no `{tenant}` or
   record IDs, so there is no IDOR surface. Phase 2 MUST scope every new
   `{id}` route to the current tenant (404 for foreign IDs) — tested in Phase 2.
2. **Raw queries / exports:** `DB::table` bypasses the Eloquent scope; every
   such query must filter by `tenant_id` (Phase 1 does; Phase 2 rule enforced
   in review + tests). No exports exist yet — future exports must scope first.
3. **Super Admin scope removal:** platform controllers intentionally read
   unscoped models; they are safe only behind `EnsurePlatformAdmin` + auth.
   A tenant must never be able to set `is_platform_admin` — see registration
   check above. No self-service role escalation path exists.
4. **Background jobs:** the only scheduled job transitions subscription statuses
   globally and writes history rows; it exposes no tenant data. No tenant-scoped
   queued jobs exist yet; future jobs must carry and re-resolve `tenant_id`.
5. **Files:** no file operations in Phase 1; `storage/app/private` is the default
   disk and there is no `public/storage` symlink. Phase 2 logo uploads use a
   per-tenant private path served only through a tenant-checked controller.
6. **Branch scoping (GAP):** `user_branch_assignments` exist but no branch
   restriction is enforced on reads in Phase 1 — there are no branch-scoped
   read routes yet. Phase 2 adds assignment management + an
   `accessibleBranchIds()` helper; Phase 3 sales/POS MUST filter by it.
   This is a known limitation, not a verified control.
7. **BUG FOUND — payment submission blocked for expired tenants:** the
   `POST /app/billing/payment` route sat inside the `subscription.usable`
   group, so an expired tenant was redirected to the billing notice instead of
   being able to pay. Fixed in Phase 2 (moved to the tenant-only group).
8. **Email verification not enforced (GAP):** `verified` middleware was not
   applied to the tenant app in Phase 1. Fixed in Phase 2 for dashboard/
   settings/onboarding; billing remains reachable so tenants can pay/verify.

## MySQL 8 compatibility — static verification only (no MySQL server here)

Migrations use only: `id`, `string`, `text`, `integer`, `unsignedInteger`,
`unsignedBigInteger`, `boolean`, `decimal`, `date`, `timestamp`, `json`,
`foreignId` (40 FKs, 26 cascade + 11 null-on-delete), 18 unique constraints,
32 indexes. No `enum`, `jsonb`, `uuid`, raw SQL, `change()` or `renameColumn`.
Five `->after()` calls (users-table extension) are MySQL-supported and ignored
by Laravel's SQLite grammar. `json` columns, `decimal(15,2)` money, and
`distinct()->count()` are all MySQL 8 compatible. **Live MySQL verification
was NOT performed** — no server exists in this sandbox. It remains a Phase 9
launch requirement: run `migrate:fresh --seed` + the full test suite against
MySQL 8 before production. SQLite behaviour is not claimed as MySQL proof.
