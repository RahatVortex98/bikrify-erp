# Bikrify ERP — Accounting & Financial Management

Double-entry accounting for Bikrify ERP (Phase 6). The General Ledger is the
financial source of truth; customer and supplier operational ledgers keep
their detail and must reconcile with it. No payment gateway, bank API, or
NBR/Mushak/VAT compliance is claimed: tax rates are configurable records
only, and bKash/Nagad/bank movements are manual records.

Defaults: currency BDT (৳), timezone Asia/Dhaka, fiscal year 1 July – 30 June
with monthly periods. Money is `decimal(15,2)` in the database and bcmath
strings in balance checks; floating-point arithmetic is never used for money
in the journal engine.

## 1. Architecture

```
Operational transaction (sale, receipt, payment, return, expense, register)
        │  same DB transaction
        ▼
AccountingPostingService ── entitlement gate: accounting module enabled?
        │  no  → no-op (Basic/SME flows unchanged)
        │  yes → resolve accounts via AccountMapping (fail safely if missing)
        ▼
JournalService::postOnce (idempotency key per source transaction)
        │  validates: ≥2 lines, positive amounts, balanced (bcmath),
        │  period open, accounts belong to tenant and are active
        ▼
journal_entries (posted) + journal_lines  ── immutable; corrections by reversal
        │
        ▼
FinancialReportService (posted lines only): trial balance, P&L,
balance sheet, cash flow, aging, statements, cash/bank books, branch report
```

Services:

- `AccountingService` — chart of accounts, mappings, fiscal years/periods,
  opening balances, permission helper, audit logging.
- `JournalService` — drafts, posting, reversal, idempotent posting,
  balances, tenant/branch-scoped queries. Posted entries are never edited
  or deleted; `postedLinesQuery` includes `posted` and `reversed` entries
  (a reversed entry's lines still happened; its reversal nets them out).
- `AccountingPostingService` — one posting method per operational event,
  deterministic idempotency keys, historical cost snapshots for COGS.
- `ExpenseService` — categories, draft → approved → accrued/paid workflow,
  private attachments.
- `CashBankService` — cash/bank accounts (child GL accounts), vouchers,
  transfers, advances, reconciliation.
- `FinancialReportService` — all reports from posted lines only.

## 2. Database schema

Migration: `2026_12_09_000501_create_phase6_accounting.php`.

| Table | Key columns / constraints |
|---|---|
| `accounts` | tenant FK, `parent_id` self-FK, `code`, `name`, `type` (asset/liability/equity/income/expense), `normal_balance`, `description`, `is_system`, `is_active`; `UNIQUE(tenant_id, code)` |
| `fiscal_years` | tenant FK, name, start/end dates, `status` open/closed, `is_default` |
| `accounting_periods` | fiscal_year FK, name, start/end, `status` open/locked |
| `journal_entries` | tenant FK, branch FK nullable, `reference`, `entry_date`, `type`, `source_type`/`source_id`, `status` draft/posted/reversed, created/posted/reversed by + timestamps, `reversal_of_id`, `idempotency_key`; `UNIQUE(tenant_id, reference)`, `UNIQUE(tenant_id, idempotency_key)` |
| `journal_lines` | journal_entry FK, account FK, branch FK nullable, `debit`/`credit` decimal(15,2), `customer_id`/`supplier_id` dimensions |
| `account_mappings` | tenant FK, `key`, account FK, `branch_id` (0 = default); `UNIQUE(tenant_id, key, branch_id)` |
| `cash_bank_accounts` | tenant FK, branch FK, account FK, name, type cash/bank, provider, account_number, opening_balance |
| `cash_bank_transactions` | cash_bank_account FK, counterpart account, type, amount, date, reference, journal_entry FK, customer/supplier, reconciled_at, `UNIQUE(tenant_id, idempotency_key)` |
| `bank_reconciliations` | cash_bank_account FK, statement date/balance, book balance, difference, reconciled_by |
| `expense_categories` | tenant FK, name, account FK (expense type), is_active; `UNIQUE(tenant_id, name)` |
| `expenses` | tenant FK, branch FK, category FK, cash_bank_account FK, supplier FK, title, amount, date, payment method/status, status draft/approved/paid/rejected, payee, attachment_path (private disk), recurring fields, created/approved by, journal_entry FK, `UNIQUE(tenant_id, idempotency_key)` |
| `tax_rates` | tenant FK, name, rate, account FK, effective_from/to, is_active |

ERD summary:

```
tenants 1──* accounts ──* journal_lines *──1 journal_entries
              │  ▲ parent/children            │  ▲ reversal_of_id
              │  └── account_mappings         ├── branches (nullable)
              └── cash_bank_accounts ──* cash_bank_transactions
fiscal_years 1──* accounting_periods
expense_categories 1──* expenses ──* journal_entries (source)
customers/suppliers ──* journal_lines (dimensions), expenses, cash_bank_transactions
```

## 3. Chart of Accounts defaults

Created by `AccountingService::ensureChartOfAccounts()` on tenant
registration (and lazily on first accounting use). 34 accounts, all
`is_system = true` (32 from Phase 6, plus 1070/2070 added in Phase 7;
existing tenants receive the two new accounts from the idempotent
`ensureDefaults` backfill — see §11):

- Assets `1000`: `1010` Cash in Hand (cash), `1020` Bank Accounts (bank),
  `1030` Accounts Receivable, `1040` Inventory, `1050` Fixed Assets,
  `1060` Other Current Assets, `1070` Employee Advances.
- Liabilities `2000`: `2010` Accounts Payable, `2020` Customer Advances,
  `2030` Supplier Advances, `2040` Loans Payable, `2050` VAT / Tax Payable,
  `2060` Other Liabilities, `2070` Salaries Payable.
- Equity `3000`: `3010` Owner Capital, `3020` Retained Earnings,
  `3030` Owner Drawings (debit-normal).
- Income `4000`: `4010` Sales Revenue, `4020` Sales Return (debit-normal
  contra-revenue), `4030` Other Income.
- Expenses `5000`: `5010` Cost of Goods Sold, `5020` Rent, `5030` Salaries,
  `5040` Utilities, `5050` Transportation, `5060` Marketing,
  `5070` Office Expenses, `5080` Purchase-related Expenses,
  `5090` Other Expenses.

Tenants may add custom accounts (unique code per tenant, parent must share
the account type, no circular parents). System accounts cannot be deleted,
have their code changed, or be deactivated. The five group/header accounts
(`1000`, `2000`, `3000`, `4000`, `5000`) have `is_postable = false` and
reject journal lines; only active, postable leaf accounts accept lines.
The journal engine also rejects party dimensions (customer/supplier)
belonging to another tenant. Control accounts such as `1010` Cash in Hand
remain postable even when they have child accounts for individual bank
accounts.

Default mappings: cash→1010, bank→1020, AR→1030, inventory→1040,
AP→2010, customer advances→2020, supplier advances→2030, VAT→2050,
retained earnings→3020, sales revenue→4010, sales return→4020,
other income→4030, COGS→5010, cash shortage→5090, cash overage→4030,
opening-balance equity→3020. Branch-specific mappings override the
default (branch_id 0) mapping.

First chart creation also seeds default cash/bank accounts ("Cash in Hand",
"Bank Account"), expense categories (Rent, Salaries, Utilities,
Transportation, Marketing, Office, Other) mapped to their expense accounts,
and a configurable "VAT 15%" tax rate effective from creation date.

## 4. Journal posting lifecycle

1. **Draft** — created via `JournalService::createDraft` (permission
   `accounting.post`, branch access checked). Editable/deletable.
2. **Posted** — `post()` validates balance and period, sets posted_by/at.
   Immutable: `updateDraft`/`deleteDraft` reject posted entries.
3. **Reversed** — `reverse()` (permission `accounting.reverse`) creates a
   new posted entry with debit/credit swapped, `type = reversal`,
   `reversal_of_id` set, idempotency key `reversal:{id}`; the original is
   marked `reversed`. Reversing an already-reversed entry returns the
   existing reversal (idempotent). Reversal of a reversal is possible and
   nets to the original state.

Reference numbers are sequential per tenant (`JE-000001`, …) under a row
lock, with the unique constraint as the final race guard. Every entry
records its source transaction (`source_type`/`source_id`) when applicable.

Locked periods: `assertPeriodOpen` rejects posting (manual or automatic)
into a locked period or a date with no period. Fiscal years are created
with 12 monthly periods; closing a fiscal year locks all its periods.

## 5. Automatic posting rules

Only completed operational transactions post. Draft/held sales and draft
purchase orders never post. Each source posts exactly once via a
deterministic idempotency key; if posting fails, the enclosing transaction
rolls back the operational change too. If the accounting module is
disabled for the tenant, every posting method is a no-op and operational
flows behave exactly as in Phases 4–5.

| Event | Key | Journal |
|---|---|---|
| Purchase receipt | `purchase-receipt:{receiptId}` | Dr Inventory / Cr Accounts Payable (received value, allocated by received-quantity share of PO line totals; final receipt absorbs rounding to the PO grand total) |
| Supplier payment | `purchase-payment:{paymentId}` | Dr AP / Cr Cash-Bank (or Cr Supplier Advances when method = advance) |
| Purchase return | `purchase-return:{returnId}` | Dr AP / Cr Inventory at original purchase cost |
| POS sale | `sale:{saleId}:main` | Dr Cash/Bank (per payment method), Dr AR (unpaid due), Dr Customer Advances (advance/store-credit/exchange-credit), Cr Sales Revenue (net of tax), Cr VAT Payable (tax_total) |
| POS sale COGS | `sale:{saleId}:cogs` | Dr COGS / Cr Inventory using each sale item's `unit_cost` snapshot and base quantity minus returned quantity — never today's product cost |
| Customer payment | `sale-payment:{paymentId}` | Dr Cash-Bank (or Customer Advances for method advance) / Cr AR. Refund rows are ignored; the return journal covers refunds |
| Sale cancellation | `sale-cancel:{id}:main` + `:cogs` | Reverses revenue/VAT/AR; paid amounts become Customer Advances (no auto-refund, as in Phase 5); COGS reversed |
| Sale return | `sale-return:{id}:main` + `:restock` | Dr Sales Return (net amount) / Dr VAT Payable (tax portion, split per returned line from the original sale item's tax rate with the same rounding the return used) / Cr AR (due reduction), Cash-Bank (refund), or Customer Advances (store credit / exchange remainder); restock only: Dr Inventory / Cr COGS at snapshot cost. Damaged goods do not increase inventory. Returns post in the period of the return date, so a return in a later period reverses VAT in that later period. |
| Expense paid | `expense:{id}` | Dr expense account / Cr Cash-Bank account |
| Expense accrued | `expense:{id}` | Dr expense account / Cr AP |
| Expense payment after accrual | `expense-pay:{id}` | Dr AP / Cr Cash-Bank (clears the payable; expense posted once) |
| Cash/bank transaction | `cashbank:{txnId}` (+ `:transfer`) | Deposit Dr Cash-Bank / Cr Owner Capital; withdrawal Dr Owner Drawings / Cr Cash-Bank; receipt Dr Cash-Bank / Cr counterpart (default Other Income); payment Dr counterpart (default AP) / Cr Cash-Bank; advances via §7; transfer Dr destination / Cr source (no income/expense) |
| Register close difference | `register:{sessionId}:diff` | Shortage Dr cash-shortage expense / Cr Cash; overage Dr Cash / Cr cash-overage income. Register movements themselves never post (sales already posted) |
| Customer opening balance | `opening:customer:{id}` | Dr AR / Cr Retained Earnings |
| Supplier opening balance | `opening:supplier:{id}` | Dr Retained Earnings / Cr AP |
| Payroll approval (Phase 7) | `payroll:{runId}:approval` | Dr Salary Expense (gross − non-advance deductions) / Cr Salary Payable (net + advance recoveries) |
| Payroll payment (Phase 7) | `payroll:{runId}:payment` | Dr Salary Payable / Cr Cash-Bank (net) / Cr Employee Advances (recoveries) |
| Salary advance paid (Phase 7) | `salary-advance:{advanceId}` | Dr Employee Advances / Cr Cash-Bank |

Payroll journals use the three Phase 7 mappings (`salary_expense` → 5030,
`salary_payable` → 2070, `employee_advances` → 1070). Signed amounts
from supplementary corrections flip the affected line's side so the
entry stays balanced; see `docs/HR_PAYROLL.md` §6 for the full policy.

Money-method resolution: `cash` → cash mapping; card/bank/bKash/Nagad/other
→ bank mapping. E-money wallets are recorded under the bank mapping; no
wallet API integration exists or is claimed.

Pharmacy dispensing (Phase 8) posts through the ordinary sale journals
above — no new mappings. The prescription link is operational data on
the sale; the GL sees a normal POS sale with COGS.

Manufacturing (Phase 9) adds accounts 1080 Work in Progress and 5095
Scrap & Wastage Loss, and mappings `work_in_progress` → 1080,
`finished_goods` → 1040, `scrap_loss` → 5095. Production journals
(type `production`) post: material issue Dr WIP / Cr Inventory;
material return Dr Inventory / Cr WIP; finished-goods receipt Dr
Inventory / Cr WIP; rejected/damaged output Dr Scrap Loss / Cr WIP;
payroll-sourced labour Dr WIP / Cr Salaries Payable; cash/bank-sourced
costs Dr WIP / Cr Cash-Bank; rework recovery Dr Inventory / Cr Scrap
Loss. Estimates never post. Corrections reverse the finished-goods
journal. See `docs/MANUFACTURING.md` §8–§9.

Presentation note: a purchase paid immediately posts receipt (Dr Inventory /
Cr AP) and payment (Dr AP / Cr Cash) as two journals whose net effect is
Dr Inventory / Cr Cash, matching the brief. This keeps the AP ledger and
the payment record auditable instead of collapsing them.

## 6. Opening balances

Customer/supplier opening balances post to the GL at creation when
accounting is enabled (`postPartyOpeningBalance`, entry date = party
created_at). Edits post only the delta (`postOpeningBalanceDelta`).
Advances are not stored as editable balances: customer advance balance =
credits − debits on the advances account filtered by the customer dimension;
supplier advance balance = debits − credits on the supplier-advances account
filtered by the supplier dimension.

Known limitation: opening-balance entry dates use the party's creation date;
posting into a locked or missing past period fails safely. Negative opening
balances are not specially handled. Tenants created before Phase 6 with
incomplete defaults are repaired by `initializeAccounting()` (see §11) —
run it before using cash/bank features for such tenants.

## 7. Receivables and payables

- **AR aging** (`FinancialReportService::arAging`): operational invoice
  dues + customer opening balances, bucketed Current / 1–30 / 31–60 /
  61–90 / 90+ days by invoice date, with an advances column and the GL AR
  balance for reconciliation (`difference` must be 0).
- **AP aging** (`apAging`): goods-received basis — received value minus
  returns minus payments per purchase — plus supplier opening balances.
  This differs from the supplier operational ledger, which is PO-total
  based; unreceived goods therefore show in the operational balance but
  not in AP aging/GL. The supplier statement shows the operational
  (PO-total) balance alongside the GL balance for that reason.
- **Supplier reconciliation** (`supplierReconciliation`, shown on the
  Payables page): opening balance, PO totals (active orders), goods not
  yet received, returns, payments, the recognized payable, the GL AP
  balance for the supplier, the GL-vs-recognized difference (must be 0),
  the operational balance, cancelled order totals, and advances held
  separately. Policy: a purchase order is a commitment, not a payable; a
  payable is recognized only on goods receipt or opening balance, so the
  same liability is never counted twice. Cancelled orders are excluded
  from recognized payables and disclosed separately because the
  operational ledger still lists them.
- **Statements**: customer/supplier operational ledger entries, dues,
  store credit (customers), advances, and the GL balance for the party
  dimension.
- **Advances**: recorded via `CashBankService::recordCustomerAdvance` /
  `recordSupplierAdvance`; applied through payment method `advance`, with
  a sufficiency check (`AccountingPostingService::assertAdvanceSufficient`)
  before the payment is created.

## 8. Financial reports

All reports read posted lines only (drafts excluded), accept date/branch
filters, and format money in BDT. CSV export is available for trial balance,
profit & loss, balance sheet, and AR/AP aging
(`AccountingExportController`, native `fputcsv`).

- **Trial Balance** — per-account debit/credit nets, totals, balanced flag.
- **General / Account Ledger** — opening balance, dated movements with
  reference/description, running and closing balances.
- **Profit & Loss** — sales revenue, sales returns, net revenue, COGS,
  gross profit, operating expenses (all expense accounts except COGS),
  other income, net profit/loss. Gross profit is never presented as net
  profit.
- **Balance Sheet** — assets, liabilities, equity plus the current fiscal
  year's profit added to equity; must satisfy Assets = Liabilities +
  Equity. The profit used is from the fiscal year containing the as-of
  date. Year-end closing (`AccountingService::closeFiscalYear`) posts one
  closing journal dated the year's last day that zeroes every income and
  expense account into Retained Earnings (profit increases it, loss
  decreases it), then locks all periods. Duplicate closing is prevented
  by the year status and a posted-closing-journal guard. A controlled
  correction reopens the year (`reopenFiscalYear`): the closing journal
  is reversed — never edited or deleted — periods unlock, and re-closing
  posts a new closing journal. After closing, a closed year's P&L nets
  to zero (nominal accounts closed) while its profit lives in Retained
  Earnings and carries into later years' balance sheets. **Branch
  policy:** a branch-filtered balance sheet is reported as balanced only
  when the branch equation holds *and* nothing is unallocated. Shared
  equity, opening balances and transactions with no branch are disclosed
  as unallocated totals with a warning in the UI; inter-branch cash
  transfers carry each line's own branch, while equity stays at
  head-office level unless explicitly allocated. Never read a branch
  sheet flagged incomplete as a standalone balanced statement.
- **Cash Flow** — simplified direct method over cash/bank accounts and
  their children; internal transfers skipped; financing = equity/loans
  counterparts, investing = fixed-asset counterparts, else operating.
  With no start date the opening balance is 0 (flows cover all time).
- **Cash Book / Bank Book** — posted lines for the `1010`/`1020` subtrees.
- **Journal Register** — tenant/branch-scoped journal list with filters.
- **Branch-wise Report** — per-branch P&L and trial-balance check.

## 9. Permissions, isolation, known limitations

Permissions (seeded by `PlatformSeeder`, 20 total including 8 new
accounting ones): `accounting.view`, `accounting.manage`, `accounting.post`,
`accounting.reverse`, `accounting.reports`, `accounting.accounts.manage`,
`accounting.expenses.manage`, `accounting.bank.manage`,
`accounting.periods.manage`. Owners/tenant admins pass
`AccountingService::requirePermission`; other users need the named role
permission. `canManageTenant()` (platform admin/owner/admin) bypasses
named checks, matching existing Phase 1–5 conventions.

Isolation: every accounting record carries `tenant_id`; queries are
tenant-scoped and staff are branch-scoped (null-branch journals are
visible to staff, matching existing report conventions). Client-supplied
tenant/branch ids are never trusted — `TenantContext` resolves the tenant
from the authenticated user and `BranchAccess` authorizes branches.
Expense attachments live on the private `local` disk under
`expenses/{tenant_id}/` and are served only after a tenant + branch check.

Known limitations (in addition to §6/§8 notes):

- Live MySQL 8 verification not performed (SQLite only); true parallel
  concurrency untested — evidence is idempotency keys, unique constraints,
  and `lockForUpdate` paths (Phase 9).
- No payment gateway; no bank/bKash/Nagad API; no NBR/Mushak/VAT/legal or
  pharmacy compliance claimed.
- Posted-entry immutability is enforced at the service layer, not by
  database triggers.
- Draft creation does not assert the period is open until posting.
- Reversal of a reversal is permitted (it nets to the original state).
- No receipt-printer hardware integration; no PDF/Excel (xlsx) export —
  CSV only. Recurring expenses are stored as configuration only and are
  never auto-generated.
- Purchase approvals remain seeded but unenforced (pre-existing).
- Phase 4/5 limitations carry over: single-location POs, no landed-cost
  allocation, counts do not freeze location, exchange excess credit
  forfeited for walk-in sales above the replacement total, cancelling a
  paid sale does not auto-refund.

## 10. New-tenant initialization

`TenantService::registerTenant()` calls
`AccountingService::ensureChartOfAccounts()` inside the registration
transaction, so every new tenant — regardless of plan — gets the default
chart, fiscal year with monthly periods, mappings, default cash/bank
accounts, expense categories, and the VAT 15% rate. Access remains
entitlement-gated: only Professional/Enterprise plans include the
`accounting` module and `accounting.journals`/`accounting.reports`
features, so Basic/SME tenants operate exactly as before with no GL
entries. Enabling accounting later for an existing tenant runs the same
initialization idempotently for accounts/mappings/fiscal year.

## 11. Existing-tenant initialization (pre-Phase 6 tenants)

`AccountingService::initializeAccounting($tenant, $actor)` (permission
`accounting.accounts.manage`, audit-logged as `accounting.initialized`)
repairs incomplete defaults for any tenant, including tenants created
before Phase 6. It is safe and repeatable:

- Creates only missing default accounts (by code, parents first), missing
  default mappings, the current fiscal year, missing cash/bank accounts
  (by name), expense categories (by name) and the VAT 15% rate.
- Corrects `is_postable = false` on the five system group accounts.
- Never overwrites existing accounts, mappings, custom settings, journals
  or balances; a second run creates zero records.
- Tenant isolation is enforced throughout (all queries tenant-scoped).

Execute from the console (run as the tenant's owner for audit logging):

```bash
php artisan bikrify:init-accounting --tenant=123   # one tenant
php artisan bikrify:init-accounting --all          # every tenant
```

The same initialization is available in the UI: Accounting Settings →
"Initialize / repair accounting defaults". Fiscal-year closing and
reopening are also available there (Close year / Reopen year buttons).
