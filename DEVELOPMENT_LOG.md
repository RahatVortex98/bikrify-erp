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


## Phase 2 — SaaS platform (packages, agreements, onboarding, billing history)
Status: COMPLETE 2026-12-09 (verified this turn)

### Verification of Phase 1 (before building)
- Git HEAD was 469587ff1649a011ff68a1e955bab8d291f6de98, status clean.
  Environment had to be restored first: PHP/Composer are outside ~ and did
  not survive a VM replacement (PHP 8.3.6 reinstalled, Composer hash-verified).
  Full evidence frozen in docs/VERIFICATION_PHASE1.md.
- Phase 1 tests re-ran: 16 passed (54 assertions). Rollback + re-migrate + seed
  verified (4 plans, 8 profiles). MySQL 8 compatibility: static analysis only
  (no MySQL server in sandbox) — live MySQL verification remains Phase 9.
- Bugs/gaps found and FIXED in Phase 2: (1) POST billing/payment was inside
  the subscription.usable group, blocking expired tenants from paying — moved
  to the tenant-only group, with a regression test; (2) email verification was
  not enforced on the tenant app — `verified` middleware added (billing stays
  reachable); (3) audit logging had only one call site — wired throughout
  Phase 2; (4) demo requests were not persisted — now stored + reviewable.
  Branch-level enforcement remains a known gap (see limitations).

### Completed
- [x] Package management (Livewire PackageManager): create/edit/activate/
  deactivate/archive, modules + features + limits (users/branches/products/
  storage/grace/trial/discount). Saving re-syncs plan entitlements for current
  subscribers in a transaction; deactivation blocked while in use.
- [x] Custom agreements + manual entitlements (Livewire TenantEntitlements on
  tenant detail): agreement modules/features/limits/price/cycle/dates; manual
  grant/revoke; effective grants shown by source (plan/agreement/manual).
- [x] Industry profile configuration (Livewire IndustryProfileManager): create/
  edit profiles, modules, inventory behaviour, active/sort order.
- [x] Onboarding wizard (Livewire, 9 steps, resumable via tenant.onboarding_step):
  company, industry + hybrid, branch, warehouse, currency/finance, products,
  customers, suppliers, team invitations, finish. Every step transactional
  and tenant-scoped. Opening stock balances are NOT faked (Phase 3 inventory).
- [x] Tenant profile & business configuration: profile edit, logo upload
  (image-only, 2 MB, per-tenant private path, gated controller), industry
  change + hybrid capabilities, branches/warehouses, team roles/branches/
  suspend, invitations (hashed tokens, 7-day expiry, single-use, user-limit).
- [x] Subscription upgrade/downgrade: tenant request + pending payment,
  admin review via change-requests page OR payment review (both apply the
  plan change transactionally), downgrade guard against current usage,
  tenant cancellation, admin direct plan assignment with the same guard.
- [x] Payment + subscription history (tenant billing history page; admin
  subscriptions page), demo-request storage + review, Super Admin manual
  business registration, audit-log viewer with filters.
- [x] Audit logging: plan/agreement/entitlement/industry/profile/branch/
  warehouse/user/payment/change-request/invitation/onboarding actions log
  actor, tenant, record, before/after, IP/UA — never passwords or tokens.
- [x] Migrations: subscription_change_requests, invitations, demo_requests.
- [x] Services: SubscriptionService plan-change/assign, EntitlementManagerService,
  TenantProfileService, InvitationService (all transactional where required).

### Commands executed
- php artisan migrate (Phase 2 tables), php artisan test, php artisan
  migrate:fresh --seed --force, live smoke test on :8124 (public pages 200,
  protected pages redirect to /login, invalid invitation page 200).

### Test results
- php artisan test: 46 passed (211 assertions) — 16 Phase 1 + 30 new Phase 2
  tests across PackageManagement, AgreementAndEntitlement, OnboardingWizard,
  IndustryAndHybrid, SubscriptionChange, AuditAndInvitation, Registration.
- Bugs found & fixed during testing: billing-notice route name after the
  route-group move; Livewire wizard Blade @if inside @foreach (rewritten as
  ternary); TenantContext not set on Livewire mounts without a prior web
  request (component now falls back to the authenticated user's tenant);
  email_verified_at not mass-assignable in test setup (forceFill).

### Known limitations (Phase 2 — honest)
- Branch enforcement: assignment management + accessibleBranchIds() exist, but
  no branch-scoped read routes exist yet to enforce them on; Phase 3 POS/sales
  MUST filter by accessibleBranchIds(). Documented in VERIFICATION_PHASE1.md.
- Invitation emails are not sent (MAIL_* not configured); the accept link is
  shown once to the inviter. Payment gateways: still manual verification only.
- Live MySQL 8 verification not performed (no server in sandbox).
- Category management, product variants, stock balances, POS: Phase 3.

### Next steps (Phase 3)
Shared retail foundation: categories/units, full product catalog, POS/sales,
customers/suppliers ledgers, purchases, inventory movements, expenses, reports.

## Phase 3 — Product catalog & inventory foundation (2026-12-09)

### Completed
- Catalog: categories + subcategories, brands, units with base-unit
  conversions (CatalogService, CatalogManager Livewire); products with SKU,
  barcode, category/brand/unit, purchase/selling/wholesale + tiered pricing,
  tax, status, images on the private disk with a tenant-gated serving route,
  industry attributes (pharmacy generic/strength/dosage/prescription flag,
  electronics warranty/serial flags, grocery perishable/weight-based,
  manufacturing classification foundation); variants with own SKU/barcode
  and prices; bundle/composite products with circular-reference rejection;
  product limit enforced from entitlements; duplicate SKU/barcode prevention
  across products + variants within a tenant (case-insensitive, service-level).
- CSV product import (atomic: any bad row rolls the whole file back, all row
  errors reported) and tenant-scoped CSV export (native fgetcsv/fputcsv, no
  new dependency; Excel files must be saved as CSV).
- Inventory ledger: stock_balances + immutable stock_movements (no
  updated_at, insert-only), opening stock (once per balance key), stock
  in/out with weighted-average cost valuation, FEFO allocation
  (earliest-expiry first, expired excluded, unbatched last), expired-batch
  sale/transfer blocking, serial-number tracking with warranty expiry,
  reservations (available = on-hand minus reserved), transfers
  (draft → approve/reserve → complete with both ledger legs → cancel),
  adjustments (draft → approve, signed quantities), counts (system snapshot
  → reconcile variances as new movements only), low-stock and expired-stock
  reporting, movement history. All operations transactional with row locks
  and per-operation idempotency keys.
- Security: BranchAccess enforcement on every inventory read/write
  (accessibleBranchIds), tenant-scoped lookups everywhere (foreign IDs 404),
  entitlement gating via `entitled:module,products|inventory` and
  `entitled:feature,inventory.transfers|adjustments` (Basic plan correctly
  403s on transfers/adjustments), audit logging for all catalog/inventory
  actions, tenant-gated image routes. Sidebar navigation now links to the
  real Phase 3 pages, gated by entitlements.
- Docs: ER diagram, architecture invariants, this log, README, and
  docs/VERIFICATION_PHASE3.md updated.

### Commands
- php artisan migrate (Phase 3 migration 000201), php artisan test,
  php artisan migrate:rollback --step=1 + migrate (rollback fixed: indexes
  dropped before columns for SQLite), php artisan migrate:fresh --seed
  --force, live smoke on :8125 (public pages 200, protected pages 302 to
  /login), route:list (77 routes).

### Test results
- php artisan test: 83 passed (344 assertions) — 46 Phase 1+2 tests still
  passing + 37 new Phase 3 tests across ProductCatalogTest (13),
  InventoryOperationsTest (14), InventorySecurityTest (10).
- Bugs found & fixed during testing: EnsureEntitled middleware parameter
  syntax (comma-separated, not colon — no Phase 1/2 route had used it);
  migration rollback failure on SQLite (index on dropped column);
  Blade `$collection->count` → `count()`; import CSV missing-column guard.

### Known limitations (Phase 3 — honest)
- True parallel concurrency was NOT tested: SQLite in-memory tests prove
  idempotency-key deduplication and sequential over-draw protection; the
  lockForUpdate code path exists but parallel-thread verification needs
  MySQL and belongs to Phase 9.
- Live MySQL 8 verification not performed (no server in sandbox); migration
  uses MySQL-compatible types and the 0-sentinel composite keys, but this is
  static compatibility only.
- Stock counts do not freeze the location: movements posted between count
  creation and completion apply against current balances using the snapshot
  variance. Complete counts promptly; a freeze mechanism is a Phase 9
  operations concern.
- Serial transfers reserve serials by quantity without a transfer reference
  on the serial row; cancelling restores only serials of the transfer's
  products at the source location. Concurrent serial transfers of the same
  product from one location should be completed sequentially.
- Product images: no image resizing/thumbnails; storage limit is not
  enforced against the plan's storage_mb entitlement yet.
- No barcode-scanner/printing support yet (POS, Phase 4). No purchase or
  sales linkage to stock yet: stock-in/out are manual operations until
  Phases 4/6 wire purchases and POS to the ledger.
- FEFO preview in the UI is read-only; the service performs the allocation.

### Next steps (Phase 4)
Retail industry workflows: POS/sales with the ledger, customer/supplier
ledgers, purchases receiving into stock, expenses, grocery/clothing/
electronics/cosmetics workflows on top of this foundation.

## Phase 4 — Purchase & supplier management (2026-12-09)

### Pre-conditions verified before starting
- Commits 6aa25fa and cb45fde preserved unrewritten; `git fetch` shows
  remote HEAD cb45fdef35decfee995b617511730304b683f221, local and remote
  histories both 4 commits, `origin/main` contains both Phase 3 commits.
- Secrets audit: no `.env`, database, key or token files tracked; no
  tokens/authorization codes in any tracked file (`git grep` clean).
  GitHub authorization was completed by the user through the official
  device flow (code 8BD9-D373, account RahatVortex98) and the push was
  verified with `git ls-remote` before Phase 4 began.

### Completed
- Suppliers: code (auto-generated or custom, case-insensitive unique per
  tenant), contact person, tax ID, credit limit, payment terms, opening
  balance, notes, status; delete blocked when purchase history exists;
  computed ledger (opening + purchases − returns − payments) with running
  balance and balance due — never stored as an editable total.
- Purchase orders: draft → ordered → partially received → received →
  cancelled; one line per product/variant; server-side totals (gross −
  discount + tax); sequential per-tenant references (PO-000001…);
  edit/delete restricted to drafts; cancel blocked once goods are
  received (returns must be used instead).
- Goods receipt: posts `purchase_in` movements through InventoryService
  in the same transaction as the receipt record; creates batches linked
  to the supplier with expiry/manufacture dates; expired-batch receipt
  blocked; serial-tracked goods require one serial per unit; partial
  receipts update status; weighted-average cost updated by the ledger.
- Returns to supplier: posts `return_out` movements (new movement type)
  with FEFO allocation when no batch is chosen; explicit-batch and
  expired-batch returns allowed; serials marked `returned`; quantity
  guards against received-minus-returned; return value reduces the
  amount owed.
- Payments: manual methods (cash/bank/bKash/Nagad/card/other), due-amount
  guard, draft/cancelled orders cannot be paid; idempotency keys on
  receipts, returns and payments return the original record on retry.
- Security: BranchAccess on every PO/receive/return/payment operation,
  tenant-scoped resolution everywhere (foreign IDs 404), purchases and
  suppliers module entitlement enforced in middleware AND services,
  purchase list scoped to the user's accessible branches, audit logging
  for all purchase/supplier actions. Sidebar links gated by entitlements.
- UI: SupplierManager (CRUD + ledger) and PurchaseManager (PO form with
  line editor, detail view, receive/return/payment panels) at
  `/app/suppliers` and `/app/purchases`.

### Commands
- php artisan migrate (Phase 4 migration 000301), php artisan test,
  php artisan migrate:rollback --step=1 + migrate + migrate:fresh --seed
  (rollback verified, incl. the suppliers unique-index drop ordering),
  live smoke on :8126 (public pages 200, protected pages 302 to /login),
  route:list (79 routes).

### Test results
- php artisan test: 109 passed (433 assertions) — 83 Phase 1–3 tests
  still passing + 26 new Phase 4 tests across PurchaseManagementTest (16)
  and PurchaseSecurityTest (10).
- Bugs found & fixed during testing: idempotency checks in
  receive/return/payment ran after the status gate, so a retried
  submission on a completed order errored instead of returning the
  original record — checks now run first; test used an unimported
  `PurchaseReceipt::class`; Livewire branch errors surfaced under the
  wrong error key.

### Known limitations (Phase 4 — honest)
- Purchase orders are single-location (one branch/warehouse per order);
  multi-location receiving against one order is not supported.
- Supplier advance payments (not linked to a purchase order) are not
  supported; payments always attach to an order.
- No purchase approvals workflow (a `purchases.approvals` feature is
  seeded but not yet enforced — Phase 7 approvals scope).
- No supplier statements PDF/Excel export yet; ledger is on-screen only.
- No landed-cost / freight allocation to received stock cost.
- True parallel concurrency and live MySQL 8 verification remain
  Phase 9 items, as in Phase 3.
- Reference sequences derive from the max row id under a lock; the
  unique per-tenant constraint is the final guard against a race.

### Next steps (Phase 6)
Awaiting user authorization. Phase 6 scope to be defined by the user;
Phase 5 is complete and committed — nothing from Phase 6 has started.

## Phase 5 — Sales Management & Point of Sale (2026-12-09)

Authorized 2026-12-09 with sections 1–6 first, then sections 7–10
(industry requirements, reports, security/negative-stock setting,
automated tests). Built in the existing modular monolith; no Phase 1–4
functionality removed or weakened.

### What was built
- POS terminal (Livewire): product search, barcode scan-and-add on Enter,
  variant/unit selection, image/SKU/price/available stock, cart quantity
  editing, unit conversion, item + invoice discounts, tax, customer
  selection and walk-in, hold/resume carts with stock reservations, draft
  sales, invoice preview, configurable receipt printing, keyboard shortcut
  (`/` focuses search), responsive layout.
- Sales invoices: sequential `INV-` references, draft/held/completed/
  cancelled/returned states, server-side pricing (customer price, then
  quantity tier, then variant/product price — client prices never
  trusted), cashier + branch + warehouse + customer association, full
  history and invoice detail, cancellation only via reversal stock
  movements, completed invoices immutable.
- Payments: cash/card/bank/bKash/Nagad/store credit/other, split and
  partial payments (feature-gated), customer credit limits, dues ledger,
  payment history, refunds as negative payment records, cash over-tender
  recorded as change. Manual records only — no gateway claimed.
- Inventory integration: checkout deducts through the Phase 3 ledger in
  the same transaction (row locks, idempotency keys); FEFO, expired-batch
  blocking, serial tracking with warranty, reservation release on cancel,
  no direct balance overwrites, complete movement history preserved.
- Returns/exchanges: full/partial, reasons, restock-or-damaged inspection
  decisions, serial validation against sold serials, batch traceability
  from original sale movements, refunds and store credit (paid portion
  only), exchanges settled as exchange credit against the replacement
  sale in one transaction.
- Cash registers: cashier-specific sessions, opening cash, automatic cash
  sale/refund movements, deposits/withdrawals/expenses, computed expected
  closing, counted cash, differences, history.
- Industry: grocery weight/unit conversion and batch-aware deduction,
  clothing variants, electronics serials/warranty, cosmetics/pharmacy
  batch+expiry+FEFO, prescription-reference requirement behind a tenant
  setting (record-keeping only, no compliance claim), wholesale tiered
  and customer-specific pricing, manufacturing compatibility only.
- Reports: daily/monthly, by product/category/customer/cashier/branch,
  payment-method breakdown, discounts/tax, returns/refunds, gross profit
  from inventory cost snapshots, outstanding dues. Revenue vs gross
  profit distinguished; net profit deliberately not calculated.
- Negative-stock tenant setting (`pos.allow_negative_stock`, default off):
  enforced in the backend ledger transaction, audit-logged on change;
  batch/serial products can never bypass allocation rules even when on.
- Entitlements enforced in services: `pos.discount`, `pos.partial_payment`,
  `pos.returns`, module gates for `pos`/`sales`/`customers`/`reports`.

### Test results
- php artisan test: 150 passed (553 assertions) — 109 Phase 1–4 tests
  still passing + 41 new Phase 5 tests across SalesPosTest (28) and
  SalesSecurityTest (13).
- Bugs found & fixed during testing: `SaleItem` fillable missing
  `serial_numbers`/`prescription_ref` (mass assignment silently dropped
  them); exchange settlement for walk-in sales (store-credit balance is
  customer-bound — exchanges now settle as exchange credit); credit-limit
  check unreachable on fully unpaid sales (now enforced after recalc);
  invoice-discount tax base (allocated proportionally before tax);
  `RegisterService` imported `BranchAccess` from the wrong namespace;
  `returnSale` closure missing the `$fromExchange` capture; POS totals
  duplicated in the component (now via `SaleService::computeTotals`).

### Known limitations (Phase 5 — honest)
- True parallel concurrency untested (needs MySQL, Phase 9); evidence is
  idempotency-key deduplication, sequential over-draw guards, and
  `lockForUpdate` code paths.
- Live MySQL 8 verification not yet done.
- No payment gateway (manual only). No receipt printer hardware
  integration — printing uses the browser print dialog.
- No barcode label printing/scanner hardware mode; barcode input is
  search by code with Enter-to-add.
- Exchange credit above the replacement total is forfeited for walk-in
  sales (no customer account to hold it).
- Cancelling a paid sale reverses stock but does not auto-refund money;
  use the returns flow for refunds.
- Receipt settings cover header/footer text only (no logo/layout options).
- No sales PDF/Excel export yet; reports are on-screen only.
- Reference sequences derive from the max row id under a lock; the
  unique per-tenant constraint is the final guard against a race.

## Phase 6 — Accounting & Financial Management (2026-12-09)

Double-entry engine, automatic posting, AR/AP, cash & bank, expenses,
financial reports. See `docs/ACCOUNTING.md` and
`docs/VERIFICATION_PHASE6.md`.

Migration: `2026_12_09_000501_create_phase6_accounting.php` (accounts,
fiscal_years, accounting_periods, journal_entries, journal_lines,
account_mappings, cash_bank_accounts, cash_bank_transactions,
bank_reconciliations, expense_categories, expenses, tax_rates).
Verified up → rollback → up in the dev DB.

Services: `AccountingService`, `JournalService`, `AccountingPostingService`,
`ExpenseService`, `CashBankService`, `FinancialReportService`. Wiring:
`TenantService` (chart init on registration), `PurchaseService`,
`SaleService`, `RegisterService`, `CustomerService`, `SupplierService`
— all postings inside the existing operational transactions, no-op when
the accounting module is disabled. 8 accounting permissions seeded
(20 total). Livewire: AccountingDashboard, ChartOfAccountsManager,
JournalManager, LedgerManager, FinancialReportsManager,
AccountingSettingsManager, ExpenseManager, CashBankManager,
ReceivablesManager, PayablesManager; 12 routes + nav, CSV export and
expense-attachment controllers.

Bugs found and fixed during Phase 6 testing: `postedLinesQuery` excluded
reversed entries, so balances went wrong after a reversal (now includes
posted + reversed); accrued-then-paid expenses re-posted the same key
and never cleared AP (now a separate `expense-pay:{id}` clearing
journal); cash-flow opening double-counted when no start date was given;
`CashBankService::nextChildCode` used SQLite-only `GLOB` (now portable
PHP parsing); `JournalService::reverse` read an unguarded description
key; `AccountingService::updateAccount` accepted unwhitelisted fields.

### Known limitations (Phase 6 — honest)
- Live MySQL 8 verification not yet done (SQLite only); true parallel
  concurrency untested (idempotency keys, unique constraints, row locks).
- No payment gateway; no bank/bKash/Nagad API; no NBR/Mushak/VAT/legal
  or pharmacy compliance claimed. Tax rates are configurable only.
- Accounting posts only for accounting-enabled tenants; Basic/SME
  operational flows are unchanged and produce no GL entries.
- AP aging/GL are goods-received based; the supplier operational ledger
  is PO-total based — see `docs/ACCOUNTING.md` §7.
- Balance sheet carries only the current fiscal year's profit to equity;
  branch-filtered balance sheets may not balance (equity/opening lines
  often have no branch). Group accounts can be posted to. Recurring
  expenses are configuration only, never auto-generated.
- Pre-Phase 6 tenants with existing accounts do not get default
  cash/bank accounts, expense categories, or tax rate backfilled.

### Test results
- `php artisan test` — 194 passed, 781 assertions (150 Phase 1–5 tests
  intact + 44 new Phase 6 tests: 25 engine, 20 integration; one
  accrued-expense test added during fixes).

### Phase 6 accounting review & correction (2026-12-09)

Focused correctness review before approval. Confirmed and fixed:
sales-return VAT reversal (returns now Dr Sales Return net + Dr VAT
Payable, split per line from the original tax rate); fiscal-year closing
(closing journal into Retained Earnings, duplicate prevention, controlled
reopen-by-reversal) and balance-sheet fiscal-year selection (as-of date,
not today); branch balance-sheet unallocated disclosure and completeness
flag; group/header account posting prevention via new `is_postable`
column (migration `2026_12_09_000502`); idempotent existing-tenant
initialization (`initializeAccounting`, `bikrify:init-accounting` command,
UI button); supplier reconciliation report explaining PO-basis vs
received-basis AP. One Phase 6 test assertion was corrected to the fixed
VAT treatment (net revenue 150.00, not 135.00). 14 regression tests added
in `tests/Feature/AccountingReviewTest.php`. Full suite: 209 passed,
923 assertions. See `docs/ACCOUNTING.md` and
`docs/VERIFICATION_PHASE6_REVIEW.md`. Live MySQL 8 verification and
parallel-concurrency testing remain outstanding.

### Phase 7: HR & Payroll (2026-12-09)

Employees (departments, designations, linked user accounts, private
documents), effective-dated salary structures with components (fixed /
percent-of-basic) that are versioned and can never be edited once used
in a payroll run, attendance with configurable shift start / late
threshold, leave types with balances and approval, salary advances
tracked separately as employee advances, and monthly payroll runs that
snapshot structure, attendance, leave, earnings, deductions and
calculation details. Approval posts Dr Salary Expense / Cr Salary
Payable; payment posts Dr Salary Payable / Cr Cash-Bank / Cr Employee
Advances; advances post Dr Employee Advances / Cr Cash-Bank. Approved
and paid runs are immutable; corrections use supplementary runs with
the same lifecycle. HR rules (working days, late thresholds, deduction
policy, advance recovery cap) are tenant settings. Payslips are
restricted to managers, payroll staff (branch-scoped) and the employee
themself. Default chart extended by two accounts (1070 Employee
Advances, 2070 Salaries Payable; 34 accounts, 19 mappings) backfilled
for existing tenants by the existing idempotent initialization.
Migration `2026_12_09_000601`. Full suite: 231 passed, 1013 assertions
(22 new HR tests). See `docs/HR_PAYROLL.md` and
`docs/VERIFICATION_PHASE7.md`. Live MySQL 8 verification and
parallel-concurrency testing remain outstanding; no statutory payroll
compliance is claimed.

### Phase 8: Pharmacy Management (2026-12-09)

Medicine metadata extending the existing product catalog (details
table + product generic/strength/dosage/manufacturer/prescription
fields, pack-unit conversion validation), batch status
(active/quarantined/recalled) with FEFO exclusion and quarantine /
release workflows, prescription records with verification, private
attachments and lifecycle, transactional dispensing through the POS
checkout with an authoritative prescription gate in SaleService
(row-locked remaining-quantity checks, idempotent replays), batch
recall lifecycle with multi-branch activation snapshots, receiving
expiry verification, supplier returns by batch, and branch-scoped
pharmacy reports with CSV export. Migration
`2026_12_09_000701`. Full suite:
246 passed, 1078 assertions (15 new pharmacy tests). See
`docs/PHARMACY.md` and `docs/VERIFICATION_PHASE8.md`. Live MySQL 8
verification and concurrency testing remain outstanding; no
regulatory compliance or messaging integration is claimed.

### Phase 9: Manufacturing Management (2026-12-09)

Product classification, versioned BOMs with approval and circular
rejection, production plans with read-only MRP (plans never reserve
stock), production orders retaining BOM snapshots, material issues
and returns through the stock ledger, transactional completions with
finished-goods receipts, QC inspections with batch quarantine and
release, rework recovery through the scrap account, scrap records,
costing with estimates never posted, planned/actual variance, WIP
accounting (new accounts 1080/5095, mappings for WIP/finished goods/
scrap), and branch-scoped reports with CSV export. Migration
`2026_12_09_000801`. Full suite: 263 passed, 1175 assertions (17 new
manufacturing tests). See `docs/MANUFACTURING.md` and
`docs/VERIFICATION_PHASE9.md`. Live MySQL 8 verification and
concurrency testing remain outstanding; no compliance claims.

### Phase 9 accounting review (2026-12-09)

Focused verification of partial-completion costing, WIP
reconciliation, and rework accounting at the founder's request
before acceptance. Found and fixed six defects: corrected
completions and rework recoveries were double-counted in WIP
allocation; order cancellation was allowed with consumed materials
(stranding WIP); standalone warehouse scrap credited WIP instead of
Inventory; rework could cumulatively recover more than was rejected;
rework completion did not close the order. Migration
`2026_12_09_000802` adds `is_recovery` to completions. 11 new tests
in `ManufacturingAccountingReviewTest`. Full suite: 274 passed,
1226 assertions. See
`docs/VERIFICATION_PHASE9_ACCOUNTING_REVIEW.md`.
concurrency testing remain outstanding; no compliance claims.

## Remaining phases
Production readiness (Phase 10) is not started; it begins only after
the Phase 9 handover is approved. Each phase gets its own log entry
with files, migrations, commands, test results, limitations,
next steps.
