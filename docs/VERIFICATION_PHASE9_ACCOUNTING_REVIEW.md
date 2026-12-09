# Verification — Phase 9 Accounting Review

Date: 2026-12-09. Requested by Tewej before Phase 9 acceptance.
Scope is limited to manufacturing costing, journal posting, stock
movements, and rework accounting. No Phase 10 work, no new features
beyond the corrections below. Environment: Laravel 12.76, PHP 8.3.6,
SQLite (local dev). Live MySQL 8 verification and concurrency testing
remain outstanding for Phase 10.

## Check 1 — Partial production costing

Example: 30 Teak Wood @ ৳100 purchased; BOM 20 wood per 10 tables;
issue 12; labour ৳300 (payroll source); complete 6 good + 1 rejected;
issue 8 more; complete 4 good.

Methods: `ManufacturingService::completeProduction`,
`consumedMaterialCost`, `actualOtherCosts`, `allocatedCost`,
`remainingWipCost`; `AccountingPostingService::postMaterialConsumption`,
`postFinishedGoods`, `postScrap`, `postProductionCost`.

### 1. First completion's ৳1,285.71

`remainingWipCost` = consumed materials (12 × ৳100 from ledger
movement totals = ৳1,200.00) + actual other costs (৳300.00 labour)
− allocated (৳0.00) = ৳1,500.00. Allocation unit =
`bcdiv(1500.00, 7.0000, 4)` = **214.2857** (bc truncation, 4 dp).
Finished-goods value = `bcmul(214.2857, 6.0000, 2)` = **৳1,285.71**.
The completion stores unit cost 214.2850 (1285.71 / 6), and the
`production_in` movement carries that unit cost; the 214.2857 rate
is used only for the FG/scrap split.

### 2. Scrap cost ৳214.28

`bcmul(214.2857, 1.0000, 2)` = **৳214.28** (2 dp truncation). A
`ScrapRecord` of 1 unit at ৳214.28 is created and posted
Dr Scrap & Wastage Loss / Cr WIP. The completion itself retains the
rejected quantity in history.

### 3. Final completion ৳800.01

Second issue adds ৳800.00, so the pool before the final completion
is 1,500.00 + 800.00 − (1,285.71 + 214.28) = **৳800.01**. Because
this completion finishes the order, `isFinal` assigns the whole
remaining pool to finished goods (scrap value 0). The extra cent is
the bc-truncation remainder: 214.2857 × 7 = 1,499.9999, truncated to
1,499.99 across the two 2-dp values, leaving 0.01 in WIP until the
final completion absorbs it. After the partial completion WIP is
৳0.01 (asserted); after the final completion WIP is ৳0.00.

### 4. Labour allocation

Labour is not allocated per completion by line item. It enters the
single remaining-WIP pool and is spread pro-rata over each
completion's output units at the same unit rate as materials. The
first completion therefore absorbs labour in proportion to its 7 of
10 planned units (through the 1,500.00 pool), and the final
completion absorbs the rest. Labour recorded after a partial
completion enters the pool before the next completion and is
absorbed by it (tested). Estimates never enter the pool.

### 5. Consistency and documentation

The policy is implemented in one place (`completeProduction` +
`allocatedCost` + `remainingWipCost`) and documented in
`docs/MANUFACTURING.md` §8, including the exclusions fixed by this
review (corrected completions, recoveries, standalone scrap) and the
post-completion-cost rule. It is consistent across partial, final,
corrected, and recovery completions.

### 6. Does WIP always reconcile to zero?

For a fully completed order: yes, provided no costs are recorded
after the final completion and the order was not cancelled with
consumed materials. Both escape routes are now controlled: (a)
cancellation with net issued materials is refused until materials
are returned; (b) costs recorded after final completion are posted
to WIP and remain visible in `remainingWipCost` (tested) until a
correction reopens the order. Rounding is absorbed by the final
completion by construction.

### 7. Costs added after a partial completion

Material issues and actual (non-estimate) costs recorded after a
partial completion are included in the live pool
(`consumedMaterialCost` sums all ledger movements; `actualOtherCosts`
sums all actual cost records) and are absorbed by the next
completion. Tested with labour recorded after the partial
completion and the remaining material issued afterwards: WIP
reconciles to ৳0.00 at final completion.

## Check 2 — Rework accounting

Methods: `QualityService::createReworkOrder`, `transitionRework`,
`completeRework`, `recordScrap`;
`AccountingPostingService::postReworkRecovery`, `postScrap`,
`postInventoryScrap`.

### Lifecycle trace (tested example)

1. Completion of 8 good + 2 rejected from 20 wood (৳2,000): FG
   ৳1,600.00, scrap record 2 units at ৳400.00, journal Dr Scrap
   Loss / Cr WIP ৳400.00.
2. The scrap record is never modified by rework (id, quantity, and
   cost asserted unchanged before/after recovery).
3. Rework order created (quantity ≤ rejected), started, completed
   under a row lock with an idempotency key.
4. Recovery completion: 2 units into the quarantined FG batch at the
   scrap value ৳400.00 via one `production_in` movement
   (unit cost 200.00, total 400.00), journal Dr Inventory (1040) /
   Cr Scrap & Wastage Loss (5095) ৳400.00. WIP untouched: balance
   ৳0.00. Inventory: 3,000 received − 2,000 issued + 1,600 FG +
   400 recovered = ৳3,000.00. Scrap account nets to ৳0.00.
5. Valuation: recovered goods carry the scrap unit value already
   charged, not a new cost. No income is recognised: the scrap
   expense is reversed only to the extent goods were genuinely
   recovered, and total inventory value equals total cost consumed
   (৳2,000) across FG and recovered units. A later sale recognises
   revenue and COGS normally from the cost snapshot.

### Guarantees verified

- **No duplicate value**: recovery credits the scrap account, not
  WIP; `is_recovery` completions are excluded from WIP allocation,
  so the same value cannot be allocated twice.
- **No artificial profit**: scrap expense reversal is capped at the
  recovered scrap value; the P&L effect nets to zero when all
  rejected units are recovered.
- **No over-recovery**: cumulative cap across all non-cancelled
  rework orders at creation, re-checked authoritatively at
  completion against completed recoveries. Creating a second
  rework order exceeding the rejected quantity is rejected.
- **No history deletion**: no update/delete of scrap records or
  completions anywhere in the rework path; the original completion
  and scrap record remain as recorded.
- **No duplicate execution**: idempotency-key replay returns the
  existing recovery completion; a fresh key on a completed rework
  order is refused (status must be in-progress), under a row lock.

## Defects found and fixed

| # | Defect | Correction |
|---|---|---|
| 1 | `allocatedCost` counted corrected completions; after a correction the FG value was counted as allocated even though the journal was reversed, understating the next completion and stranding WIP. | Corrected completions excluded from `allocatedCost`. |
| 2 | `allocatedCost` counted rework-recovery completions, whose journals credit the scrap account, not WIP. | Migration `000802` adds `is_recovery`; recoveries excluded. |
| 3 | Cancelling an order with consumed materials stranded their value in WIP with no completion left to absorb it. | Cancel refused while net issued quantity > 0; return materials first. |
| 4 | Standalone warehouse scrap credited WIP for stock that never entered WIP. | `postInventoryScrap`: Dr Scrap / Cr Inventory; excluded from WIP allocation. Completion-linked scrap still credits WIP. |
| 5 | Multiple rework orders could cumulatively recover more than was rejected. | Cumulative cap at creation and at completion. |
| 6 | Rework completion did not update order status when planned quantity was reached through recovery. | Order marked completed with `actual_finish` when produced ≥ planned. |

## Tests

New file `tests/Feature/ManufacturingAccountingReviewTest.php`,
11 tests, 51 assertions — all passing:

- partial completion costing breakdown and exact journals
- WIP holds the 0.01 truncation remainder; final completion absorbs it
- costs added after partial completion allocated to final completion
- corrected completion does not double-count allocation
- cancel blocked while materials are consumed
- cancel after material return clears WIP
- standalone scrap credits Inventory, not WIP
- rework recovery journals and no duplicate value
- rework cannot recover more than rejected (incl. duplicate execution)
- recovery does not distort later completion allocation
- cost recorded after final completion stays visible in WIP

Full suite: **274 passed, 1226 assertions** (263/1175 before this
review). No existing test was weakened or removed. Migration
`2026_12_09_000802` applied, rolled back, and re-applied.

## Remaining limitations

- Materials issued during an active rework order enter WIP and are
  absorbed only by a later ordinary completion; if none follows,
  they remain as visible unallocated WIP.
- A completion with rejected output but zero remaining WIP creates
  no scrap record; rework recovery of such units is valued at zero.
- Live MySQL 8 verification and true concurrency testing remain
  outstanding for Phase 10.
