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
- Stock (implemented in Phase 3, `InventoryService`): every change =
  `stock_movements` row + `stock_balances` update inside a DB transaction
  with `lockForUpdate()` on the balance row. Movements are insert-only; the
  model has no `updated_at` and no update/delete path exists. FEFO: outbound
  stock without an explicit batch is allocated from `batches` ordered by
  `expiry_date` ascending (nulls last, unbatched stock last), excluding
  expired batches; explicit sale/transfer from an expired batch is rejected.
  Valuation is weighted average cost per balance key. Reservations hold
  `reserved_quantity` against available stock (`quantity - reserved`).
  Transfers post `transfer_out` + `transfer_in` legs at the source average
  cost; adjustments and counts post signed `adjustment_*` / `count_*`
  movements. Duplicate submissions are ignored via per-tenant
  `idempotency_key` on movements. Branch access is enforced by
  `BranchAccess` (service + UI), never by frontend filtering alone.
  `variant_id`/`batch_id` use the `0` sentinel for "none" in stock tables so
  composite unique keys behave identically on MySQL and SQLite.
- Accounting (Phase 6): every journal entry balanced (sum debits == credits),
  posted entries immutable except via reversing entry; reports read from ledger.
- Sales: idempotency key on POS submit; completed sales never deleted —
  returns/reversals only.
- Purchases (Phase 4): a purchase order's money is derived from its
  lines (gross − discount + tax, server-side); `paid_amount` and
  `returned_total` are recomputed from payments/returns, never edited
  directly. Goods receipt and returns post `purchase_in` / `return_out`
  movements through `InventoryService` in the same transaction as the
  receipt/return records, with the receipt/return as the movement
  reference. Supplier balances are computed from opening balance +
  purchases − returns − payments in `SupplierService::ledger`, never
  stored as editable totals.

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

## 10. What Phase 2 delivered

Package management (Livewire), custom agreements + manual entitlements,
industry profile configuration, 9-step resumable onboarding wizard, tenant
profile/logo/branches/team/invitations, upgrade/downgrade workflows with a
usage guard, billing + subscription history, audit logging throughout.
See DEVELOPMENT_LOG.md and docs/VERIFICATION_PHASE2.md.

## 11. What Phase 3 delivered

Product catalog and inventory foundation: categories/subcategories, brands,
units with base-unit conversions, full products (pricing incl. wholesale and
tiered pricing, tax, status, images on the private disk, industry attributes
for pharmacy/electronics/grocery/wholesale/manufacturing), variants with
their own SKU/barcode, bundle/composite products, CSV import (atomic) and
export; and a stock movement ledger (`stock_balances` + immutable
`stock_movements`) with opening stock, stock in/out, FEFO batch allocation,
expiry blocking, serial tracking, weighted-average valuation, low-stock and
expired-stock reporting, reservations, transfers (draft → approve/reserve →
complete/cancel), adjustments (draft → approve) and stock counts (snapshot →
reconcile variances). Branch authorization is enforced on every inventory
read/write; tenant isolation and entitlement gating are tested. POS/sales,
expenses, accounting, HR and manufacturing workflows remain Phases 5–8.
See DEVELOPMENT_LOG.md and docs/VERIFICATION_PHASE3.md.

## 12. What Phase 4 delivered

Purchase and supplier management: supplier master data (code, contact,
tax ID, credit limit, payment terms, opening balance) with a computed
ledger (opening + purchases − returns − payments) and balance due;
purchase orders (draft → ordered → partially received → received →
cancelled, one line per product/variant, server-side totals, sequential
references); goods receipt posting `purchase_in` movements to the Phase 3
ledger with batch creation (supplier-linked), expiry blocking and serial
tracking; returns to supplier posting `return_out` movements with FEFO
allocation and serials marked returned; supplier payments with due-amount
guards. Branch authorization, tenant isolation, module entitlement and
idempotency are enforced in `PurchaseService`/`SupplierService` and
tested. Expenses, accounting, HR and manufacturing workflows remain
Phases 6–8. See DEVELOPMENT_LOG.md and docs/VERIFICATION_PHASE4.md.

## 13. What Phase 5 delivered

Sales management and point of sale. `SaleService` is the single
transactional core: draft/held sales, checkout (re-pricing from master
data, reservation release, one ledger `sale_out` call, payment recording,
register linkage, cost snapshots for gross profit), cancellation via
reversal `return_in` movements, returns (new `return_in` movements,
batch traceability from the original sale, serial restock through the
ledger's reuse path), and exchanges (return + replacement settled as
exchange credit in one transaction). Prices resolve customer price →
quantity tier → variant/product price; invoice discounts are allocated
proportionally before tax. Payments are manual records (cash, card,
bank, bKash, Nagad, store credit, other) with due-amount guards, cash
change handling, credit limits and computed customer dues; no gateway
is claimed. `RegisterService` owns cashier sessions with computed
expected cash. `ReportService` reports revenue and gross profit from
cost snapshots and never net profit. The negative-stock tenant setting
(`pos.allow_negative_stock`, default off, audit-logged) is enforced in
`InventoryService::stockOut` and can never bypass batch/serial rules.
Branch authorization, tenant isolation, entitlement checks
(`pos.discount`, `pos.partial_payment`, `pos.returns`) and idempotency
are enforced in the services and tested. See DEVELOPMENT_LOG.md and
docs/VERIFICATION_PHASE5.md.

## 14. What Phase 6 delivered

Double-entry accounting and financial management. `AccountingService`
owns the default chart (32 accounts in Phase 6, extended to 34 in
Phase 7 with 1070 Employee Advances and 2070 Salaries Payable;
19 mappings including salary expense/payable/employee advances),
branch overrides over the default,, fiscal years with monthly periods and locking, and opening
balances. `JournalService` is the posting engine: drafts, balanced posting
(bcmath, ≥2 lines, positive amounts, period-open check), reversal entries,
idempotent `postOnce`, and posted/reversed-aware balances. Posted entries
are immutable at the service layer. `AccountingPostingService` posts
automatically — inside the same transaction as the operational change —
for purchase receipts, supplier payments, purchase returns, sales
(incl. COGS from cost snapshots), customer payments, cancellations,
sale returns, expenses, cash/bank transactions, and register closing
differences; it is a no-op when the tenant's accounting module is
disabled, preserving Basic/SME behavior. `ExpenseService` (draft →
approved → accrued/paid, private attachments, accrual-then-pay clearing
journal) and `CashBankService` (child GL accounts, vouchers, transfers,
advances, reconciliation) complete the operational side.
`FinancialReportService` builds trial balance, ledger, P&L, balance sheet
(Assets = Liabilities + Equity), cash flow, AR/AP aging, statements,
cash/bank books, journal register, and branch reports from posted lines
only, with CSV export for the main reports. Eight accounting permissions
were seeded; Phase 7 added `hr.manage` and `hr.payroll` (22 total,
`hr.view` pre-existing). Livewire pages cover dashboard, chart of accounts,
journals, ledger, reports, cash & bank, receivables, payables, expenses,
and settings; routes are entitlement-gated (`entitled:module,accounting`,
expenses under `entitled:module,expenses`). See `docs/ACCOUNTING.md` and
`docs/VERIFICATION_PHASE6.md`. Live MySQL 8 verification remains
outstanding; local verification used SQLite.

## 15. Phase 6 accounting review & correction

A focused correctness review found and fixed six issues: sales-return
VAT reversal (per-line net/tax split), fiscal-year closing with
Retained Earnings transfer and as-of-date balance sheets, branch
balance-sheet unallocated disclosure, `is_postable` posting rules for
group/header accounts, idempotent initialization for pre-Phase 6
tenants, and a supplier reconciliation report distinguishing PO
commitments from recognized payables. See `docs/ACCOUNTING.md` §§3, 5, 7,
8, 11 and `docs/VERIFICATION_PHASE6_REVIEW.md`.


## 16. What Phase 7 delivered

HR & payroll. `HrService` owns departments, designations, employees
(branch-authorized, tenant-scoped), private employee documents,
effective-dated salary structures (overlap rejection, supersede by
closing the open structure, edit forbidden once referenced by a
payroll item), attendance (late minutes from the configured shift
start; duplicate days rejected) and leave (overlap and balance checks
on approval). HR rules — working days, shift start, late threshold,
lates-per-deduction-day, advance recovery cap — are tenant settings in
`TenantSetting` (`hr.*`), with no statutory rates hardcoded.
`PayrollService` generates draft runs that snapshot the structure,
attendance, leave, earnings, deductions and calculation details per
employee; absence/late/unpaid-leave deductions use a daily rate over
the month's configured working days; advance recovery is FIFO and
capped by the configured percentage of net-before-recovery. Approval
posts Dr Salary Expense / Cr Salary Payable and payment posts Dr
Salary Payable / Cr Cash-Bank / Cr Employee Advances through
`AccountingPostingService` (signed-line handling keeps supplementary
corrections balanced); both are idempotent and no-ops when accounting
is disabled. Salary advances follow draft → approved → paid, posting
Dr Employee Advances / Cr Cash-Bank, and are recovered only through
payroll. Approved/paid runs are immutable; corrections are
supplementary runs (same lifecycle, `corrects_run_id`). Payslip access
is restricted to managers, branch-scoped `hr.payroll` holders, and the
linked employee themself; documents are served from private
tenant-isolated storage via `HrAccessController`. Livewire pages cover
dashboard, employees, attendance, leave, payroll, advances and HR
settings; routes are entitlement-gated (`entitled:module,hr`). See
`docs/HR_PAYROLL.md` and `docs/VERIFICATION_PHASE7.md`.

## 17. What Phase 8 delivered

Pharmacy management on the existing catalog, ledger, purchasing, POS
and accounting stack. `PharmacyService` owns medicine metadata
(extension table over the existing product fields), batch
quarantine/release/traceability, prescription lifecycle and
attachments (private disk), recall lifecycle with multi-branch
activation snapshots, and branch-scoped reports. Batch blocking is
enforced at the ledger level: `InventoryService::fefoAllocations`
never allocates expired/quarantined/recalled batches and
`assertBatchUsable` rejects explicit choices for sales and transfers.
`PharmacyDispensingService` dispenses only through
`SaleService::checkout` inside one transaction; the authoritative
prescription gate in `SaleService::completeSale` (via
`PharmacyService::assertPrescriptionLinks`, row-locked) validates a
linked prescription and records the links before stock moves, and
returns release quantities back to the prescription. Purchase
receipts reject already-expired batches and carry manufacturer data
through `resolveBatch`. Seven new pharmacy permissions were seeded
(29 total). See `docs/PHARMACY.md` and
`docs/VERIFICATION_PHASE8.md`.

## 18. What Phase 9 delivered

Manufacturing on the existing catalog, ledger, purchasing, POS and
accounting stack. `ManufacturingService` owns product classification,
BOM versioning and circular checks, read-only MRP explosion
(including subassemblies), plans, orders with immutable BOM
snapshots, material issues/returns, transactional completions with
cost allocation, corrections by journal reversal, and costing with
estimates that never post. New stock movement types
`production_in` / `production_out` / `production_return` flow
through `InventoryService` (whitelisted, FEFO and batch-usability
rules apply, negative stock never allowed for issues), and finished
goods are received in batches that QC can quarantine and release
through the same batch-status mechanism as pharmacy. `QualityService`
owns templates, inspections, rework recovery, and scrap.
`AccountingPostingService` posts consumption, receipts, scrap,
labour, and rework recovery with journal type `production` and
idempotency by source; the chart gained 1080 Work in Progress and
5095 Scrap & Wastage Loss (36 accounts, 22 mappings). Ten new
manufacturing permissions were seeded (39 total). See
`docs/MANUFACTURING.md` and `docs/VERIFICATION_PHASE9.md`.
