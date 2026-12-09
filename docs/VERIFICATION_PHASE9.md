# Verification — Phase 9 Manufacturing Management

Date: 2026-12-09. Environment: Laravel 12.76, PHP 8.3.6, SQLite (local
dev). Live MySQL 8 verification remains outstanding and is preserved
for Phase 10; nothing below claims MySQL proof. PHP was restored from
cached packages after a VM replacement before testing.

## Scope verified

Product classification, BOM versioning/approval/circular rejection,
plan non-reservation, MRP with subassembly explosion, BOM snapshots,
material issues/returns with guards, failure rollback, idempotent
issues and completions, partial completion, overproduction rejection,
QC quarantine/release and sale blocking, rework recovery, scrap,
costing (estimates unposted), variance, completion correction,
tenant/branch isolation, permissions, reports, pages, CSV export,
and unchanged prior phases.

## Commands

- `php artisan migrate` — migration `2026_12_09_000801_create_phase9_manufacturing`
  applied; rolled back (`migrate:rollback --step=1`) and re-applied
  successfully (`migrate:status` Ran).
- `php artisan route:list --json` — 123 routes (116 after Phase 8 + 7 manufacturing routes).
- `php artisan test` — **263 passed, 1175 assertions** (246/1078 after
  Phase 8 + 17 new manufacturing tests, 97 assertions).
- `php artisan test --filter=ManufacturingTest` — 17 passed, 97 assertions.

## New tests (tests/Feature/ManufacturingTest.php)

Classification and invalid-type rejection; BOM lifecycle
(draft→approved, edit forbidden, version copy with lines);
circular BOM rejection through subassemblies; plan creating no stock
movement with MRP shortage 20 required / 10 available / 10 suggested
and planned cost ৳1,000; snapshot preserved after a new BOM version
is activated; subassembly explosion (10 bikes × 2 frames × 5 steel =
100); issue guards (over-issue, non-BOM product, expired batch);
multi-line failure rolling back issues, costs, and movements;
duplicate issue idempotency plus material return restoring stock and
remaining requirement; the full lifecycle below; estimates never
posting while payroll-sourced labour posts Dr WIP / Cr Salaries
Payable; duplicate completion idempotency and overproduction
rejection; correction reversing the journal, removing stock, and
preserving history; rework recovering rejected goods through the
scrap account into a quarantined batch; tenant/branch isolation and
permission denial; reports, all six pages, CSV export, and Basic-plan
403; favourable usage variance (−৳20).

## Worked lifecycle (test_complete_lifecycle_with_purchase_qc_and_accounting)

1. Purchase 30 Teak Wood @ ৳100 from Timber Co; receipt posts stock
   (30 units) and Dr Inventory / Cr AP ৳3,000.
2. BOM v1: 20 wood per 10 tables. Plan for 10 tables approved and
   released; no stock moves.
3. Order released and started. Issue 12 wood → stock 18; material
   cost ৳1,200 in WIP.
4. Labour cost ৳300 (payroll source) posts Dr WIP / Cr Salaries
   Payable.
5. Partial completion: 6 good + 1 rejected. WIP ৳1,500 over 7 units
   (bc-truncated unit ৳214.2857): finished goods ৳1,285.71 into
   batch FG-001 (quarantined pending QC), scrap ৳214.28 (Dr Scrap /
   Cr WIP), order partially completed.
6. QC fail quarantines the batch; a POS sale of the table is
   rejected (no usable stock). QC pass releases the batch.
7. Issue remaining 8 wood; final completion of 4 tables posts
   ৳800.01 (absorbing the truncation cent). Order completed, 10
   produced.
8. Reconciliation: WIP account 1080 balance ৳0.00; Inventory 1040
   balance ৳3,085.72 (= 3000 − 1200 + 1285.71 − 800 + 800.01);
   6 posted `production` journals; `remainingWipCost` ৳0.00.

## Chart and permissions

36 default accounts (34 after Phase 7 + 1080 WIP + 5095 Scrap Loss)
and 22 mappings (19 + work_in_progress, finished_goods, scrap_loss).
39 permissions seeded (29 after Phase 8 + 10 manufacturing). Two
pre-existing count assertions in AccountingEngineTest and
AccountingReviewTest were updated with comments to the new counts;
no test was weakened.

## Defects found and fixed during testing

- `Unit::findOrFail(0)` in BOM line saving when a component has no
  unit: unit is now optional, validated only when present.
- Wrong namespace import for `BranchAccess` in
  ManufacturingService (`App\Services\BranchAccess`, not
  `App\Support\Tenancy\BranchAccess`).
- Missing `QualityInspection` import in ManufacturingService
  (resolved to the service namespace).
- `resolveBatch` did not accept a batch status: finished-goods
  batches are now created quarantined when QC has not passed.
- Correction of a quarantined FG batch was blocked by the usable
  batch guard: authorized corrections pass `allow_blocked_batch`
  (write-off semantics); ordinary issues still cannot move blocked
  batches.

## Already-correct / preserved

- Phases 1–8 intact: full suite passes with no regressions. Phase
  1–8 code changes are additive only: new `production_in` /
  `production_out` / `production_return` movement types with ledger
  whitelists, batch-usability blocking for production issues,
  `batch_status` on inbound batch creation, two chart accounts and
  three mappings, ten permissions, and one navigation block.
- No production-readiness work started. No payment gateway,
  messaging, or compliance claims.

## Known limitations

See `docs/MANUFACTURING.md` §13. In addition: the final completion
absorbs bc-truncation cents into finished-goods value (documented
allocation policy); corrections require `accounting.reverse` in
addition to manufacturing permissions when accounting is enabled.
