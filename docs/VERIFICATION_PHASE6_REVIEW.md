# Verification — Phase 6 Accounting Review & Correction

Date: 2026-12-09. Follow-up to `docs/VERIFICATION_PHASE6.md`. Environment:
PHP 8.3.6, Laravel 12.76, SQLite (local dev; live MySQL 8 verification
remains outstanding — see Remaining limitations).

During this review the VM was replaced and PHP disappeared again
(known fragility); PHP 8.3.6 with all required extensions was restored
from cached `.deb` packages (`dpkg -i`, same recipe as Phase 6) before
testing. No code was lost: the project lives under `~/workspace`.

## Commands executed

```bash
php artisan migrate --force                          # 2026_12_09_000502 applied
php artisan migrate:rollback --step=1 --force        # rolled back cleanly
php artisan migrate --force                          # re-applied
php artisan test                                     # full suite (see below)
```

## Test results

```
php artisan test
Tests: 209 passed (923 assertions)
```

Breakdown: 195 Phase 6 tests (150 Phase 1–5 + 45 Phase 6), plus 14 new
regression tests in `tests/Feature/AccountingReviewTest.php`
(133 assertions). One pre-existing Phase 6 test assertion was corrected
to the fixed VAT treatment (net revenue 150.00, not 135.00 — the old
value encoded the defect); no test was weakened or removed.

## Issues already correct (verified by inspection + tests)

- Sale cancellation reverses VAT Payable and revenue in full
  (`AccountingPostingService::postSaleCancellation`).
- COGS uses historical cost snapshots; restock-only inventory reversal;
  damaged returns never increase inventory.
- Duplicate posting protection (idempotency keys), period locking,
  posted-entry immutability, reversals, tenant/branch isolation,
  cash/bank reconciliation, and opening-balance posting all held under
  review; no defects found in those paths beyond the items below.

## Confirmed defects fixed

1. **Sales-return VAT (critical).** Returns debited Sales Return for the
   full tax-inclusive total and never debited VAT Payable, overstating
   revenue reversal and leaving VAT overstated. Fixed: each returned line
   is split into net and tax from the original sale item's tax rate with
   the return's own rounding; Dr Sales Return (net) + Dr VAT Payable
   (tax) / Cr cash/AR/advances (total).
2. **Fiscal-year closing did not exist.** `closeFiscalYear` only locked
   periods; prior-year profit never entered equity. Fixed: closing
   journal zeroes income/expense accounts into Retained Earnings,
   duplicate closing prevented, controlled reopen reverses the closing
   entry. `balanceSheet` also used the fiscal year containing *today*
   instead of the as-of date — fixed with `fiscalYearForDate`.
3. **Branch balance sheets silently dropped unallocated balances.**
   Fixed: branch sheets now disclose unallocated assets/liabilities/
   equity/current profit, report `branch_complete`, and are only
   "balanced" when complete; the UI warns on incomplete branch sheets.
4. **Group/header accounts accepted journal lines.** Fixed: new
   `accounts.is_postable` flag (migration `000502`), five system group
   accounts non-postable, engine rejects group/inactive accounts and
   cross-tenant party dimensions.
5. **Existing tenants had no initialization path.** Fixed: idempotent
   `initializeAccounting()` backfills missing defaults without
   overwriting anything, plus `php artisan bikrify:init-accounting`
   and a UI button in Accounting Settings.
6. **Supplier reconciliation was implicit.** The PO-basis vs
   received-basis difference was only documented. Fixed:
   `supplierReconciliation()` explains every component, and the
   Payables page displays it. Policy stated: a PO is a commitment, not
   a payable; cancelled orders are disclosed, not recognized.

## Regression tests added (14)

Returns: partial, full, multiple tax rates, tax rounding (৳99 + 15%),
store credit, credit sale, cross-period (Dec sale, Jan return).
Supplier: unreceived-goods reconciliation (difference 0, explained
difference = unreceived), cancelled-order exclusion, advance separation.
Closing: two consecutive years (profit 800, then loss 200), duplicate
prevention, reopen + correction + re-close (retained earnings 550),
closing journal dating. Branch: unallocated disclosure, fully-allocated
balance. CoA: group/inactive rejection, control-account posting.
Initialization: idempotency, custom data/journal preservation, mapping
preservation, audit log, artisan command.

## Database changes

- Migration `2026_12_09_000502_add_is_postable_to_accounts.php`: adds
  `accounts.is_postable` (default true) and backfills the five system
  group accounts to false. Rollback verified.

## Remaining limitations (preserved)

- Live MySQL 8 verification not performed; true parallel concurrency
  untested (idempotency keys, unique constraints, row locks remain the
  evidence). Phase 9.
- No payment gateway; no bank/bKash/Nagad API; no NBR/Mushak/VAT/legal
  or pharmacy compliance claimed.
- Posted-entry immutability is service-layer only; draft creation does
  not assert the period is open until posting; reversal of a reversal is
  permitted.
- Recurring expenses are configuration only; purchase approvals remain
  seeded but unenforced; Phase 4/5 limitations carry over.

## Git

Commit hashes and the GitHub push verification are recorded in the
Phase 6 review handover report.
