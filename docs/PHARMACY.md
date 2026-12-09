# Pharmacy Management — Phase 8

A specialized pharmacy industry module on the existing catalog,
inventory, purchasing, POS, and accounting infrastructure. One shared
codebase: the `pharmacy` module is entitlement-gated (Enterprise plan
in the seeded plans; the pharmacy industry profile). No parallel
stock, financial, customer, or supplier ledger is created.

## 1. Medicine catalog

The existing `products` table already carries `generic_name`,
`strength`, `dosage_form`, `manufacturer`, and `requires_prescription`.
Phase 8 adds a one-to-one `medicine_details` extension for
pharmaceutical category, registration/reference number, storage
instructions, temperature-sensitivity, and pack size with a pack unit.
Pack units must convert from the product's base unit through the
existing unit-conversion system (e.g. Strip of 10 Tablets), so strips,
tablets, bottles, and packs convert consistently and incompatible
units are rejected. Changing medicine metadata never rewrites past
transactions: sale items and prescription items snapshot the values
they were created with.

Dosage forms are a fixed list: Tablet, Capsule, Syrup, Suspension,
Injection, Cream, Ointment, Drops, Inhaler, Gel, Lotion, Suppository,
Powder, Spray, Patch, Other.

## 2. Batches, FEFO, expiry and quarantine

Batches live on the existing `batches` table, extended with a stored
`status` (`active` / `quarantined` / `recalled`), `manufacturer`,
quarantine fields, and an optional `recall_id`. Quantities always come
from `stock_balances` / `stock_movements`; batch status never stores a
quantity.

Rules, enforced in `InventoryService`:

- FEFO allocation takes the earliest-expiring usable batch first.
  Expired, quarantined, and recalled batches are never allocated.
- Explicit batch choices for sales and transfers are rejected by
  `assertBatchUsable` when the batch is expired, quarantined, or
  recalled.
- A batch expiring today is still sellable today (Asia/Dhaka dates).
- Receiving an already-expired batch is rejected at purchase receipt.
- Quarantine requires a reason and `pharmacy.batch.manage`; release
  requires the batch to be quarantined and not expired. Both are
  audit-logged.
- `Batch::effectiveStatus()` reports `expired` when the expiry date
  has passed, regardless of stored status; `depleted` is a reporting
  state (zero stock), not a stored status.

Batch traceability (`PharmacyService::batchTraceability`) lists stock
by branch, every stock movement, and every purchase receipt for the
batch — purchases, sales, returns, and transfers included.

## 3. Prescriptions

Tables: `prescriptions`, `prescription_items`,
`prescription_dispensings`.

- Reference `RX-000001` per tenant. Fields: patient name/contact,
  prescriber name, prescription date, validity date (default: today +
  the tenant's configured validity window), notes, private attachment,
  created-by, verified-by, status.
- Items snapshot strength and dosage instructions, with quantity
  prescribed, quantity dispensed, refill allowance, and per-item
  verification status.
- Lifecycle: draft → submitted → verified → partially dispensed →
  fully dispensed; rejected and cancelled branches. A fully dispensed
  prescription cannot be cancelled. A prescription whose validity date
  has passed is not dispensable, whatever its stored status.
- **An uploaded prescription is never treated as legally valid.**
  Verification is a separate, explicit, permission-controlled act
  (`pharmacy.prescriptions.manage`) that verifies every item.
- Attachments are stored on the private disk under
  `pharmacy-prescriptions/{tenant_id}/…` and served only through
  `PharmacyAccessController` (404 for other tenants, 403 without
  `pharmacy.prescriptions.view` and branch access).
- Prescription history is preserved: records are never deleted, and
  dispensing/verification/cancellation are audit-logged.

## 4. Dispensing through POS

`PharmacyDispensingService::dispense` runs one transaction:

1. Lock the prescription and its items; require verified status and
   an unexpired validity date, and branch match.
2. Validate each line against remaining permitted quantity and
   batch usability (an explicitly chosen batch must belong to the
   medicine and not be blocked; otherwise FEFO allocates).
3. Complete the sale through `SaleService::checkout` — the same
   transactional POS core, pricing, stock ledger, payments, and
   accounting posting as any other sale.
4. Record one `prescription_dispensings` row per (sale item, batch)
   from the stock movements the ledger actually posted.
5. Increment dispensed quantities and recompute the prescription
   status. Replaying the same idempotency key returns the completed
   sale without dispensing twice.

The authoritative gate lives in `SaleService::completeSale` via
`PharmacyService::assertPrescriptionLinks`: when a sale carries a
`prescription_id`, every prescription-required line must link to a
verified, in-date prescription item with enough remaining quantity
(items are row-locked, so concurrent checkouts cannot over-dispense).
Sales without a linked prescription keep the pre-existing
tenant-setting rule (a prescription reference string when
`pos.require_prescription_record` is on). Non-prescription sales of
ordinary products are unchanged.

Returns: `SaleService::returnSale` calls
`PharmacyService::releaseReturnedDispensing`, which returns the
restocked quantity to the prescription and recomputes its status.

## 5. Batch recalls

Table: `batch_recalls`. Lifecycle: draft → submitted → approved →
active → completed (cancelled only before activation).

Activation (approved only, idempotent):

1. Finds every matching batch (by batch record, or by product +
   batch number) across all branches and warehouses.
2. Sets them `recalled` with `recall_id` — blocking all further
   sales, dispensing, and transfers.
3. Snapshots remaining stock per batch and identifies historical
   sale ids (from stock movements) and purchase receipt ids for
   manual follow-up.
4. Audit-logs the activation.

Batches are never deleted. No customer is contacted automatically —
there is no messaging integration; the affected-transaction lists are
for manual follow-up. Recall-related supplier returns use the existing
purchase-return flow (by batch); quarantine and write-offs use the
existing inventory adjustment system.

## 6. Purchase integration

Purchase receipts accept `manufacturer`, `manufacture_date`, and
batch fields through the existing `resolveBatch` path, and reject
already-expired batches at receiving. Supplier returns by batch use
the existing purchase return service, which posts `return_out`
through the ledger. Received value, AP, and supplier accounting are
unchanged (Phase 4/6 flows).

## 7. Reports

`PharmacyService` reports, all tenant- and branch-scoped (staff see
only assigned branches):

- Batch-wise stock (with usable quantity excluding blocked batches).
- Near-expiry (configurable window, default 90 days) and expired.
- Recalled and quarantined stock.
- Medicine sales, generic-wise sales, and profitability (revenue −
  COGS from sale-item cost snapshots; gross profit only).
- Prescription dispensing history and partial prescriptions.
- Supplier medicine purchases (receipts with batch and supplier).
- Quarantine/recall audit history.
- CSV export for batch stock, expiry, medicine sales, and dispensing
  via `PharmacyExportController`.

Settings (`pharmacy.expiry_warning_days`,
`pharmacy.prescription_validity_days`) are tenant settings, editable
in Pharmacy Settings by `pharmacy.manage` holders.

## 8. Permissions

Seeded (29 permissions total; `pharmacy.manage` pre-existed):

`pharmacy.view`, `pharmacy.manage`, `pharmacy.prescriptions.view`,
`pharmacy.prescriptions.manage`, `pharmacy.dispense`,
`pharmacy.recall.manage`, `pharmacy.batch.manage`, `pharmacy.reports`.

Only authorized users may verify prescriptions, dispense, initiate
or activate recalls, or release quarantined stock. Managers/owners
pass all checks, as elsewhere.

## 9. Pages and routes

Entitlement-gated (`entitled:module,pharmacy`) under `/app/pharmacy`:
dashboard, medicines, batches, prescriptions, dispense, recalls,
reports, settings; attachment and recall-document delivery;
`/pharmacy/export/{report}` CSV downloads. Livewire components:
`PharmacyDashboard`, `MedicineManager`, `BatchManager`,
`PrescriptionManager`, `DispensingManager`, `RecallManager`,
`PharmacyReportsManager`, `PharmacySettingsManager`.

## 10. Limitations

- No drug-license, NBR, or regulatory compliance is claimed; the
  module is an operational record and dispensing-control system.
- No messaging integration: recalls never auto-contact customers.
- No barcode-scanner hardware beyond the existing POS keyboard-wedge
  flow; no e-prescription or insurer integrations.
- Refills are recorded (`refills_allowed`/`refills_used`) but no
  separate refill-authorization workflow is implemented; refills
  dispense against the same prescription quantities.
- Dispensing requires full payment data at checkout (cash over-tender
  is change, as in POS); credit dispensing follows the existing
  customer-credit rules when a customer is linked.
- Live MySQL 8 verification and genuine concurrency testing remain
  outstanding for Phase 10; SQLite behavior is not MySQL proof.
