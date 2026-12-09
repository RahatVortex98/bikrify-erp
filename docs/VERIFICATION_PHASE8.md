# Verification — Phase 8 Pharmacy Management

Date: 2026-12-09. Environment: Laravel 12.76, PHP 8.3.6, SQLite (local
dev). Live MySQL 8 verification remains outstanding and is preserved
for Phase 10; nothing below claims MySQL proof.

## Scope verified

Medicine metadata, batch status/quarantine/traceability, FEFO with
blocked batches, prescription lifecycle, transactional dispensing
(partial/full/over/duplicate/cancelled/expired), multi-branch recall,
purchase receipt batch data and supplier returns, attachment access
control, tenant/branch isolation, accounting integration, reports,
pages, and unchanged non-pharmacy POS behavior.

## Commands

- `php artisan migrate` — migration `2026_12_09_000701_create_phase8_pharmacy`
  applied; rolled back and re-applied successfully (`migrate:status` Ran).
- `php artisan route:list --json` — 116 routes (105 after Phase 7 + 11 pharmacy routes).
- `php artisan test` — **246 passed, 1078 assertions** (231/1013 after
  Phase 7 + 15 new pharmacy tests, 65 assertions).
- `php artisan test --filter=PharmacyTest` — 15 passed, 65 assertions.

## New tests (tests/Feature/PharmacyTest.php)

Medicine details + dosage-form/pack-unit validation; FEFO earliest
expiry first (5 from the early batch, 1 from the late batch);
expired-stock sale blocked with no completed sale; quarantine blocks
FEFO allocation and release restores it (reason required); full
prescription lifecycle with partial (4/10) then full dispensing,
dispensing record carrying the deducted batch; over-dispensing
rejected; duplicate submission under one idempotency key producing
exactly one sale and no double-counted quantity; cancelled and
validity-expired prescriptions undispensable; recall draft →
submitted → approved → active blocking allocation in two branches,
snapshot totalling 8 units, completion, batch record preserved;
attachment 200 for owner / 404 for another tenant; branch-assigned
staff blocked from another branch's prescription and seeing no rows;
dispensing posting SALE journals (posted); expiry/batch-stock
reports; all 8 pharmacy pages 200 for Enterprise, 403 for Basic;
purchase receipt storing manufacturer + supplier on the batch and
supplier return reducing batch stock 10 → 8; prescription return
releasing 4 units (dispensed 10 → 6, status back to partial);
non-prescription POS checkout unchanged.

## Accounting evidence

Dispensing uses the existing sale journals (Dr Cash/Bank, Cr Sales
Revenue, Cr VAT Payable, Dr COGS / Cr Inventory). No new accounting
mappings were introduced. The `journal_entries.type = sale` posted
entry assertion passes in `test_dispensing_posts_accounting_journals`.

## Permissions

29 permissions seeded (22 after Phase 7 + 7 new pharmacy
permissions; `pharmacy.manage` pre-existed). No existing permission
was changed.

## Already-correct / preserved

- Phases 1–7 intact: full suite passes with no regressions and no
  test was weakened. The only Phase 1–7 code changes are additive:
  `InventoryService` batch blocking, `SaleService` prescription gate
  and return release, `PurchaseService` receiving expiry check (which
  matches the pre-existing Phase 4 test expectation), `Batch` status
  fields, and `Sale`/`SaleItem` prescription links.
- One real defect was found and fixed during testing: a nullable
  service dependency (`?PharmacyService $pharmacy = null`) was not
  resolved by Laravel's container, so the prescription gate never
  ran. It is now a required constructor dependency; the regression is
  covered by the dispensing tests asserting `prescription_id` and
  `prescription_item_id` on the completed sale.
- No manufacturing or production-readiness work started.
- No payment gateway, messaging, or compliance claims.

## Known limitations

See `docs/PHARMACY.md` §10. In addition: refills are recorded but
have no separate authorization workflow; dispensing history for a
sale split across batches records one row per batch.
