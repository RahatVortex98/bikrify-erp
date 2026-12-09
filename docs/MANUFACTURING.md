# Manufacturing Management — Phase 9

A manufacturing module on the existing catalog, inventory ledger,
purchasing, POS, accounting, and HR infrastructure. The entitlement
module key is the seeded `production` module (Enterprise plan;
manufacturing industry profile). No parallel stock, financial, or
product system is created: every stock movement goes through
`InventoryService`, and every ledger posting goes through the
existing journal engine.

## 1. Product classification

`products.manufacturing_type` classifies a product as `raw_material`,
`component`, `semi_finished`, `finished_product`, `packaging`,
`consumable`, or `by_product`. Classification is metadata only; it
never changes pricing, stock, or sales behaviour. It drives MRP
subassembly expansion: only `semi_finished` components with an active
BOM are exploded further.

## 2. Bills of materials

Tables: `boms`, `bom_lines`.

- Reference `BOM-000001` per tenant; version numbers are sequential
  per finished product. `production_quantity` states how much output
  the listed quantities produce (e.g. 20 kg of wood per 10 tables).
- Lines: component, quantity, unit (validated against the existing
  unit-conversion system), wastage percent (0–100), optional
  substitute product, notes.
- Lifecycle: draft → submitted → approved → active; archived
  supersedes. Activating a version archives other active versions of
  the same product. Only one active version per product.
- Editing is forbidden once a version is approved/active or used by
  a released order. Changes require a new version (copied from the
  old one, lines included).
- Circular BOMs are rejected at creation and during explosion
  (direct and through subassemblies, depth capped at 10).
- A released production order stores a full BOM snapshot
  (`bom_snapshot` JSON). Later BOM edits and new versions never
  alter a released order's requirements.

## 3. Planning and MRP

Table: `production_plans` (draft → submitted → approved → released →
cancelled).

**A plan never reserves or consumes stock.** Releasing a plan only
creates a production order. `ManufacturingService::materialRequirements`
explodes the BOM (with wastage and subassemblies) and compares it
with on-hand minus reserved stock at the plan/order branch and
warehouse, reporting required / available / shortage / suggested
purchase. It is read-only. Planned material cost values requirements
at current weighted-average cost (falling back to purchase price).

## 4. Production orders

Table: `production_orders` (draft → approved → released → in progress
→ partially completed → completed; cancelled only before completion).

- Creation requires a BOM (explicit, or the latest active BOM for
  the product); release requires an approved/active BOM.
- Orders are branch/warehouse scoped through `BranchAccess`, and
  staff see only their assigned branches.
- Execution logs (`production_logs`) record start, progress,
  wastage, downtime, and notes. Logs are history; they never move
  stock by themselves.

## 5. Material issues and returns

Table: `material_issues` (kinds `issue` / `return`).

- Issues run only on open orders (released / in progress / partially
  completed), plus orders with an active rework order. The product
  must be in the released BOM snapshot, or a declared substitute of
  a snapshot line; quantity may not exceed the remaining snapshot
  requirement (scaled to planned quantity, wastage included, net of
  earlier issues and returns). Issues never allow negative stock,
  regardless of the POS negative-stock setting.
- Expired, quarantined, and recalled batches can never be issued:
  `InventoryService::assertBatchUsable` covers `production_out`,
  and FEFO never allocates blocked batches.
- Each issue posts one `production_out` stock movement (referenced
  to the issue record, idempotent by key), records a material cost
  line at the ledger movement cost, and posts Dr Work in Progress /
  Cr Inventory. A failed multi-line issue rolls back every line.
- Returns post `production_return` movements and the reverse
  journal (Dr Inventory / Cr WIP), limited to the net issued
  quantity.

## 6. Completion and finished-goods receipt

Table: `production_completions`.

`completeProduction` runs one locked transaction:

1. Replay check by idempotency key — a retried request returns the
   existing completion; stock is never received twice.
2. Guards: open order, positive output, good quantity within the
   planned quantity.
3. Cost allocation (see §8). Good quantity enters stock through a
   `production_in` movement, in a new batch for batch-tracked
   finished goods (batch number supplied or auto-generated). The
   batch is quarantined unless a passing QC inspection already
   covers the order — finished goods are held pending QC by
   default. Rejected and damaged quantities never enter stock.
4. Journals: Dr Inventory (finished goods) / Cr WIP for the good
   value; Dr Scrap & Wastage Loss / Cr WIP for rejected/damaged
   value, with `scrap_records` created for the rejected quantity.
5. Order produced quantity and status update (partial or complete).

Corrections: `correctCompletion` reverses the finished-goods journal
(requires `accounting.reverse`), removes the received stock through
the ledger (authorized removal may take quarantined stock out), and
marks the completion corrected. The completion, consumption, and
scrap history are never deleted. Materials stay consumed; only the
finished-goods receipt is undone. A corrected completion is excluded
from later WIP allocation, because its value is back in WIP after
the reversal.

Cancelling an order is refused while net issued materials remain:
return the materials first, so their value never strands in WIP
with no completion left to absorb it.

## 7. Quality, rework, and scrap

Tables: `quality_templates`, `quality_checkpoints`,
`quality_inspections`, `inspection_results`, `rework_orders`,
`scrap_records`.

- Templates define checkpoints per stage (incoming / in-process /
  finished goods). Inspections record per-checkpoint pass/fail; a
  passed inspection requires every required checkpoint to pass.
- A failed, conditional, or rework-required inspection quarantines
  the finished-goods batch; a passed inspection releases it. QC
  therefore blocks ordinary sale of held goods through the same
  batch mechanism as pharmacy recalls.
- Rework orders recover rejected output: completing rework receives
  the quantity into a quarantined batch at the scrap value already
  charged, posting Dr Inventory / Cr Scrap & Wastage Loss (a
  recovery, not new WIP). Recovery is capped cumulatively at the
  rejected quantity of the original completion, across all rework
  orders for it, and is idempotent. The original scrap record is
  never modified. Recoveries are flagged `is_recovery` and excluded
  from WIP allocation. Rework may also issue additional materials
  while the rework order is active; those materials enter WIP and
  are absorbed by the next ordinary completion, or remain visible
  as unallocated WIP if none follows.
- Order-linked scrap (completion-linked) removes damaged material
  through a `damage_out` movement and posts Dr Scrap & Wastage
  Loss / Cr WIP at ledger cost. Standalone warehouse scrap of
  material that never entered WIP posts Dr Scrap & Wastage Loss /
  Cr Inventory instead, and does not reduce remaining WIP. Scrap
  records are never deleted.

## 8. Costing and variance

Table: `production_costs` (material / labour / packaging / overhead /
other; estimate flag; source; optional employee and cash/bank links).

- Material cost comes only from ledger movement totals of issues
  minus returns — never from typed-in figures.
- Labour, packaging, overhead, and other costs are recorded
  explicitly. **Estimates are costing-only and never post.**
  Actual costs post only with a real source: payroll-linked labour
  posts Dr WIP / Cr Salaries Payable; a cash/bank-linked cost posts
  Dr WIP / Cr that account. Sourceless actual costs are recorded
  unposted for review.
- Allocation policy: at each completion, the WIP still unabsorbed
  (consumed materials + actual other costs − earlier completions
  and scrap) is spread over that completion's output (good +
  rejected + damaged). The final completion absorbs any remainder,
  including bc rounding cents, so WIP clears for the order.
  `allocatedCost` counts only uncorrected, non-recovery
  completions plus completion-linked scrap; corrected completions
  (value returned to WIP by reversal), rework recoveries (credited
  from the scrap account, never WIP), and standalone warehouse
  scrap are excluded. Costs recorded after a partial completion
  enter the pool and are absorbed by the next completion. Costs
  recorded after the final completion are posted to WIP and stay
  visible in `remainingWipCost` until a correction reopens the
  order; they are never silently absorbed or written off.
- Variance: planned (BOM at current costs) vs actual totals and
  unit costs, plus material usage variance (issued vs
  BOM-required-with-wastage at planned unit costs).
- Costs reconcile: WIP account balance for an order equals
  consumed + actual costs − completions − scrap, and is zero when
  the order completes with all costs allocated. See
  `docs/VERIFICATION_PHASE9.md` for the worked example.

## 9. Accounting integration

New default chart accounts (idempotent `ensureDefaults`, existing
tenants included): `1080 Work in Progress` (asset) and `5095 Scrap &
Wastage Loss` (expense). New mappings: `work_in_progress` → 1080,
`finished_goods` → 1040 (existing Inventory), `scrap_loss` → 5095.
Journal type `production` is used for all manufacturing postings;
every posting is idempotent by source id and a no-op when the
accounting module is disabled. No estimated cost ever reaches the
ledger. The balance sheet and P&L pick the new accounts up
automatically (they sum all accounts by type).

| Event | Journal |
|---|---|
| Material issue | Dr WIP / Cr Inventory |
| Material return | Dr Inventory / Cr WIP |
| Finished-goods receipt | Dr Inventory / Cr WIP |
| Rejected / damaged output | Dr Scrap Loss / Cr WIP |
| Actual labour (payroll source) | Dr WIP / Cr Salaries Payable |
| Actual cost (cash/bank source) | Dr WIP / Cr Cash-Bank account |
| Rework recovery | Dr Inventory / Cr Scrap Loss |
| Completion correction | Reversal of the FG receipt journal |

## 10. Reports

`ManufacturingReportService`, all tenant- and branch-scoped, with
CSV export: BOMs, plans, orders (with status counts), consumption
(with net totals), aggregate shortage across open orders, finished
production, cost and variance, wastage/scrap, QC (with status
counts), rework, and branch-wise summaries.

## 11. Permissions

Seeded (39 permissions total): `manufacturing.view`,
`manufacturing.manage`, `manufacturing.bom.manage`,
`manufacturing.plan.manage`, `manufacturing.order.manage`,
`manufacturing.material.issue`, `manufacturing.production.execute`,
`manufacturing.quality.manage`, `manufacturing.cost.view`,
`manufacturing.reports`. Managers/owners pass all checks, as
elsewhere. Recording costs requires `manufacturing.manage`;
viewing costs requires `manufacturing.cost.view`.

## 12. Pages and routes

Entitlement-gated (`entitled:module,production`) under
`/app/manufacturing`: dashboard, BOMs, plans, orders, quality,
reports, and `/manufacturing/export/{report}` CSV downloads.
Livewire components: `ManufacturingDashboard`, `BomManager`,
`PlanManager`, `OrderManager`, `QualityManager`,
`ManufacturingReportsManager`.

## 13. Limitations

- No production scheduling, capacity planning, or machine
  management; dates are planning fields only.
- No barcode/hardware integration beyond the existing POS flow; no
  integration with external MES/ERP systems.
- Overhead is recorded as explicit charges or estimates; there is
  no automatic overhead absorption rate engine.
- Labour costs are recorded amounts linked to employees or payroll
  sources; no automatic payroll-run linkage or statutory payroll
  rules are claimed.
- Batch-level QC hold requires batch-tracked finished goods;
  non-batch-tracked output is received without a batch and QC
  status is recorded only.
- Live MySQL 8 verification and genuine concurrency testing remain
  outstanding for Phase 10; SQLite behaviour is not MySQL proof.
