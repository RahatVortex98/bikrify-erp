# Bikrify ERP — Architecture (Phase 1, approved 2026-12-09)

**Owner:** Tewej (solo founder, product owner) — Bikrify, Bangladesh
**Stack (as specified, no Laravel 13):** PHP 8.3, Laravel 12, MySQL 8 (production), Livewire 3, Tailwind CSS, Alpine.js, Vite.
**Local dev adaptation (this sandbox only):** SQLite is used for Phase 1 development/testing because this VM has no MySQL server and ~550 MB free RAM. All migrations use MySQL-compatible types (no SQLite-only constructs); switching to MySQL is a `.env` change (`DB_CONNECTION=mysql`) + `php artisan migrate`. Production checklist in `docs/PRODUCTION.md` requires MySQL 8 before launch. This is documented, not hidden.

## 1. One codebase, modular monolith

```
app/
  Http/Controllers/        # thin: validate, call service, return view/redirect
  Http/Middleware/         # TenantContext, EnsureSubscriptionActive, EnsureEntitled
  Livewire/                # POS, dashboards (Phase 3+)
  Models/                  # Eloquent, BelongsToTenant where tenant-owned
  Services/                # business logic: TenantService, EntitlementService,
                           # SubscriptionService, StockService, FefoService (Ph.5),
                           # AccountingService (Ph.7), etc. No business rules in controllers/views.
  Policies/                # authorization per model
  Support/Tenancy/         # TenantContext, BelongsToTenant trait, TenantScope
  Support/Entitlements/    # entitlement checks, never hardcoded in controllers
  Console/Commands/        # scheduler jobs: expiry alerts, subscription expiry
routes/
  web.php                  # public site + tenant app + super-admin (separate prefix/guard logic)
database/migrations/       # ordered, one domain per file group, FKs + indexes
tests/Feature/            # tenant isolation, entitlements, subscription, FEFO, etc.
```

Boundaries (namespaces by domain, not by layer alone): Platform/SaaS, Tenancy,
Auth, Subscription/Entitlements, Catalog, Sales/POS, Inventory, Procurement,
Accounting, HR, Pharmacy, Manufacturing, Reporting, Notifications.

## 2. Tenancy — shared DB, `tenant_id` everywhere

- Every tenant-owned table has `tenant_id` (indexed, FK to `tenants`, cascade/restrict per domain).
- `BelongsToTenant` trait adds a global scope filtering to the current tenant and
  auto-fills `tenant_id` on create. `TenantContext` holds the resolved tenant for
  the request/job; resolution is central: authenticated user's `tenant_id`
  (tenant users) or explicit super-admin impersonation context — never a
  client-submitted `tenant_id` (see `EnsureTenantContext`: any `tenant_id` in
  request input is ignored for scoping).
- Super Admin (`is_platform_admin=true`, `tenant_id=NULL`) sees platform tables
  only via dedicated controllers under `/admin`; tenant data is accessed only
  through an explicit, audited super-admin view, never by switching scope silently.
- Cross-tenant tests: create Tenant A + B, assert A cannot read/update/delete
  B's product/sale by ID, export, or direct query without scope.
- Branch/warehouse scoping is a second layer: `branch_id`/`warehouse_id` on
  transactions; users limited to assigned branches via `user_branch_assignments`.

## 3. Industry profiles — configuration, not code forks

`industry_profiles` rows (seeded): general_retail, grocery, clothing, electronics,
cosmetics, pharmacy, wholesale, manufacturing. Each profile declares:
`modules` (JSON), `product_attributes` (JSON), `inventory_behaviour`
(`batch_tracked`, `serial_tracked`, `expiry_tracked`, `fefo`, `variant_tracked`,
`unit_conversions`), `pos_layout`, `report_keys`.
Tenant's active profile(s) live in `tenant_settings` / `tenant_entitlements`;
navigation and validation read the profile + entitlements, never `if ($industry==...)`
branches in controllers. Hybrid tenants may enable extra capabilities if entitled.

## 4. Entitlements — single engine

`module_registry` / `feature_registry` (seeded catalogue) →
`subscription_plans` + `plan_modules`/`plan_features` →
`tenant_entitlements` (plan-derived + custom-agreement overrides) →
`EntitlementService::can($tenant, $feature)` / `::moduleEnabled(...)` /
`::checkLimit($tenant, 'users'|'branches'|'products'|'storage_mb')`.
Middleware `EnsureEntitled:feature` + service-level checks on every write.
Views only *hide* navigation; the backend enforces.

## 5. Subscriptions & payments (manual verification first)

States: `trial, pending_payment, active, grace, expired, suspended, cancelled`.
`subscriptions` (one current + history in `subscription_histories`) is separate
from `subscription_payments`. Payment flow: tenant submits payment
(bKash/Nagad/bank/cash + reference) → `pending` → Super Admin approves/rejects →
approval activates/extends subscription (transactional, audited). No gateway
is claimed until configured and tested. Scheduler: daily job moves
`active → grace → expired` per plan grace period, notifies, never deletes data.

## 6. Money, stock, accounting invariants

- Money: `decimal(15,2)` (BDT), never float. Tax/discount computed server-side.
- Stock: every change = `stock_movements` row + `stock_balances` update inside a
  DB transaction with `lockForUpdate()` on the balance row. FEFO: allocate from
  `inventory_batches` ordered by `expiry_date`, excluding expired/blocked.
- Accounting (Phase 7): every journal entry balanced (sum debits == credits),
  posted entries immutable except via reversing entry; reports read from ledger.
- Sales: idempotency key on POS submit; completed sales never deleted —
  returns/reversals only.

## 7. Security

Bcrypt hashing, CSRF, validation server-side, policies, rate limiting on auth,
secure uploads (MIME/size, stored outside public root via `storage/`), audit
logs (actor/action/tenant/record/before-after, no passwords/tokens), security
headers, no debug in production.

## 8. UI

Dark-navy sidebar (`#0F1E3A`-family), white/light-gray content, Tailwind
components in `resources/views/components/`, Livewire for POS/dashboard.
Navigation is rendered from entitlements + role + industry profile.

## 9. What Phase 1 delivers (this turn)

Foundation only: Laravel 12 skeleton, tenancy + auth + roles/branches,
industry profiles + plan/module/feature registries + 4 seeded packages,
entitlement engine, subscription lifecycle skeleton, Super Admin dashboard
with real DB values, public site pages, tenant dashboard with real KPIs,
tenant-isolation + entitlement tests passing. Phases 2–9 remain open and are
tracked in `DEVELOPMENT_LOG.md` — nothing is claimed complete beyond what
tests prove.
