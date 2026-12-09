# Verification — Phase 3: Product Catalog & Inventory Foundation

Frozen evidence for the Phase 3 handover. Commit:
`6aa25facc58963cb7fe83e79ee74d1fbb57ff7e8` (branch `main`, working tree
clean at commit time). Verified 2026-12-09 on the local sandbox
(PHP 8.3.6, Laravel 12.76, SQLite dev database).

## 1. Test evidence

Command: `php artisan test`

Result: **83 passed (345 assertions)** — 46 Phase 1+2 tests still passing
(211 assertions) + 37 new Phase 3 tests (134 assertions):

- `ProductCatalogTest` (13): product create/update + audit; duplicate
  SKU/barcode within tenant (incl. case-insensitive barcode); same SKU
  allowed in another tenant; variant SKU sharing the tenant namespace;
  categories/brands/units + delete guards; bundle components + circular
  rejection; price tiers + `priceFor`; product-limit enforcement; CSV
  import atomicity + export tenant scoping; tenant-scoped product pages;
  Livewire product form with variant; pharmacy fields for pharmacy tenants.
- `InventoryOperationsTest` (14): opening stock once-only + weighted
  average valuation; negative stock blocked; FEFO earliest-expiry-first;
  expired batches blocked (receipt, explicit sale, FEFO) + expiry-before-
  manufacture rejected; serial tracking incl. duplicates/mismatch;
  transfer lifecycle with reservation; transfer cancel releases
  reservation; adjustment signed movements + average-cost recompute; count
  reconciliation posts variance only; reservations reduce available stock;
  low-stock detection; idempotent resubmission posts once; variant stock
  tracked separately; ledger immutability (no `updated_at`).
- `InventorySecurityTest` (10): cross-tenant stock invisibility + service
  branch rejection; unassigned staff blocked; assigned-branch staff OK,
  unassigned-branch blocked; cross-tenant transfer approval fails;
  Basic plan 403 on transfers/adjustments (route + service); SME plan OK;
  audit logging without secrets; duplicate-key resubmission posts once;
  Livewire branch enforcement; product-image route tenant-gated (404).

## 2. Migration verification

- `php artisan migrate` runs migration
  `2026_12_09_000201_create_phase3_catalog_inventory` (16 new tables +
  15 columns added to `products`).
- Rollback verified: `migrate:rollback --step=1` then `migrate` both
  succeed after the fix below. `migrate:fresh --seed --force` restores
  seeded platform data; full suite re-passes afterwards.

## 3. Findings fixed during Phase 3

1. **EnsureEntitled parameter syntax.** Routes used
   `entitled:module:products`; Laravel passes middleware parameters
   comma-separated, so the middleware received one argument and threw
   "too few arguments". Fixed to `entitled:module,products` (and
   `entitled:feature,inventory.transfers` etc.). No Phase 1/2 route had
   used the middleware, so no earlier behavior changed; the middleware
   docblock was corrected too.
2. **Migration rollback on SQLite.** Dropping `products` columns that
   carry indexes failed during SQLite's table rebuild. `down()` now
   drops the `brand_id`/`unit_id` indexes in a separate step before
   dropping the columns.
3. **Blade collection property.** `$p->variants->count` → `count()`.
4. **CSV import missing columns.** Rows from files without optional
   columns (e.g. no `status`) raised "undefined array key". Guarded
   with null coalescing.

## 4. Isolation and access vectors (re-checked)

- **IDOR:** every Phase 3 lookup is tenant-scoped (`where tenant_id`)
  or branch-scoped via `BranchAccess`; foreign IDs 404 (tested for
  transfers, products, images, exports). No controller/service reads
  `tenant_id` from request input; `TenantContext` resolves from the
  authenticated user only.
- **Branch scoping (the Phase 1/2 gap — now closed for inventory):**
  `BranchAccess::assertCanAccessBranch/Warehouse` is called by
  `InventoryService` on every operation and by Livewire components for
  list scoping. Staff with no assignments get `[]` and cannot move stock;
  staff act only in assigned branches (tested at service, Livewire and
  HTTP levels). Dashboard balances filter to `accessibleBranchIds()`.
- **Exports:** product CSV export is scoped to the resolved tenant
  before streaming (tested: no cross-tenant rows).
- **Files:** product images live on the private `local` disk under
  `tenants/{id}/products/{productId}/` and are served only through the
  tenant-gated controller (404 for foreign tenants). No
  `public/storage` symlink is used.
- **Jobs:** no new queued jobs in Phase 3. Future tenant jobs must
  carry/re-resolve `tenant_id` (unchanged rule).
- **Entitlements:** enforced in middleware AND in
  `InventoryService::requireFeature` for transfers/adjustments, AND in
  `ProductService` for the product limit. Frontend hiding is never the
  only control.
- **Audit:** catalog/inventory actions logged with actor, tenant,
  record and before/after summaries; no passwords, tokens or prices
  beyond operational values.

## 5. MySQL 8 compatibility (static only — NOT live-verified)

Migration uses only `id, string, text, integer, unsignedInteger,
unsignedBigInteger, boolean, decimal, date, timestamp, json, foreignId`.
No `enum`, `jsonb`, `uuid`, raw SQL, `change()` or `renameColumn`. The
`0`-sentinel `variant_id`/`batch_id` composite keys are valid on MySQL
and SQLite alike. **Live MySQL 8 verification has still not been
performed** (no server in the sandbox) and remains a Phase 9 launch
requirement. SQLite behavior is not claimed as MySQL proof.

## 6. Remaining gaps and known bugs (honest list)

- True parallel concurrency not tested (idempotency + sequential guards
  proven; `lockForUpdate` path present; parallel verification needs
  MySQL — Phase 9).
- Stock counts do not freeze the location during an open count.
- Serial transfers reserve by quantity without a transfer reference on
  the serial row; concurrent serial transfers of the same product from
  one location should run sequentially.
- No image resizing/thumbnails; plan `storage_mb` limit not yet enforced
  on uploads.
- No barcode scanning/printing, no purchase/sales linkage to the ledger
  yet (Phases 4/6).
- FEFO preview in the UI is read-only; allocation is done by the service.
- Seeded package prices/limits remain unconfirmed editable defaults.
- No Super Admin account created yet; mail (`MAIL_*`) unconfigured;
  manual payments only; no compliance claims made.

## 7. Smoke test

Development server on port 8125: `/`, `/pricing`, `/login` → 200;
all `/app/products*` and `/app/inventory*` routes → 302 to `/login`
for guests. Authenticated rendering is covered by Livewire feature
tests (pages assert OK for owners/staff as applicable).
