<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\BatchRecall;
use App\Models\Branch;
use App\Models\MedicineDetail;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Product;
use App\Models\SaleReturn;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Pharmacy management on top of the existing catalog, inventory ledger,
 * purchasing, POS and accounting infrastructure. No parallel stock or
 * financial ledger is created: batch quantities always come from
 * StockBalance/StockMovement, and sales always go through SaleService.
 *
 * Batch statuses: active / quarantined / recalled (stored). Expired and
 * depleted are derived (see Batch::effectiveStatus and reports).
 * Quarantined and recalled batches are excluded from FEFO allocation
 * and rejected by InventoryService::assertBatchUsable for sales and
 * transfers. A prescription upload is never treated as legal
 * validation: dispensing requires explicit verification by an
 * authorized user.
 */
final class PharmacyService
{
    public const DOSAGE_FORMS = [
        'Tablet', 'Capsule', 'Syrup', 'Suspension', 'Injection', 'Cream',
        'Ointment', 'Drops', 'Inhaler', 'Gel', 'Lotion', 'Suppository',
        'Powder', 'Spray', 'Patch', 'Other',
    ];

    public function __construct(private EntitlementService $entitlements) {}

    public function requirePharmacy(Tenant $tenant, User $actor): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'pharmacy')) {
            throw ValidationException::withMessages(['module' => 'Pharmacy is not included in your package. Please upgrade.']);
        }
    }

    public function requirePermission(User $actor, string $key): void
    {
        if ($actor->canManageTenant() || $actor->hasPermission($key)) {
            return;
        }
        throw new AuthorizationException('You do not have permission to perform this pharmacy action.');
    }

    public function settings(Tenant $tenant): array
    {
        $values = TenantSetting::where('tenant_id', $tenant->id)->whereIn('key', [
            'pharmacy.expiry_warning_days', 'pharmacy.prescription_validity_days',
        ])->pluck('value', 'key')->all();

        return [
            'expiry_warning_days' => (int) ($values['pharmacy.expiry_warning_days'] ?? 90),
            'prescription_validity_days' => (int) ($values['pharmacy.prescription_validity_days'] ?? 30),
        ];
    }

    public function saveSettings(Tenant $tenant, User $actor, array $data): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.manage');
        $warning = (int) ($data['expiry_warning_days'] ?? 90);
        $validity = (int) ($data['prescription_validity_days'] ?? 30);
        if ($warning < 0 || $validity < 0) {
            throw ValidationException::withMessages(['settings' => 'Expiry warning and prescription validity windows cannot be negative.']);
        }
        TenantSetting::updateOrCreate(['tenant_id' => $tenant->id, 'key' => 'pharmacy.expiry_warning_days'], ['value' => (string) $warning]);
        TenantSetting::updateOrCreate(['tenant_id' => $tenant->id, 'key' => 'pharmacy.prescription_validity_days'], ['value' => (string) $validity]);
        AuditService::log('pharmacy.settings_updated', $tenant->id, $actor, Tenant::class, $tenant->id, null, ['expiry_warning_days' => $warning, 'prescription_validity_days' => $validity]);

        return $this->settings($tenant);
    }

    // ------------------------------------------------------------------
    // Medicine metadata (extends the existing product)
    // ------------------------------------------------------------------

    public function setMedicineDetails(Product $product, User $actor, array $data): MedicineDetail
    {
        $this->requirePharmacy($product->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.manage');
        $dosageForm = $data['dosage_form'] ?? $product->dosage_form;
        if ($dosageForm !== null && ! in_array($dosageForm, self::DOSAGE_FORMS, true)) {
            throw ValidationException::withMessages(['dosage_form' => 'Unsupported dosage form.']);
        }
        $updates = array_intersect_key($data, array_flip(['generic_name', 'strength', 'dosage_form', 'manufacturer', 'requires_prescription']));
        if ($updates !== []) {
            $product->update($updates);
        }
        $packUnit = null;
        if (! empty($data['pack_unit_id'])) {
            $packUnit = Unit::where('tenant_id', $product->tenant_id)->findOrFail((int) $data['pack_unit_id']);
            // Pack units must convert from the product's base unit (e.g.
            // Strip of 10 Tablets): derived from the product unit.
            if ((int) $packUnit->id !== (int) $product->unit_id && (int) $packUnit->base_unit_id !== (int) $product->unit_id) {
                throw ValidationException::withMessages(['pack_unit_id' => 'The pack unit must convert from the product unit.']);
            }
        }
        $detail = MedicineDetail::updateOrCreate(
            ['tenant_id' => $product->tenant_id, 'product_id' => $product->id],
            [
                'pharma_category' => $data['pharma_category'] ?? null,
                'registration_number' => $data['registration_number'] ?? null,
                'storage_instructions' => $data['storage_instructions'] ?? null,
                'temperature_sensitive' => (bool) ($data['temperature_sensitive'] ?? false),
                'pack_size' => $data['pack_size'] ?? null,
                'pack_unit_id' => $packUnit?->id,
            ],
        );
        AuditService::log('pharmacy.medicine_updated', $product->tenant_id, $actor, Product::class, $product->id, null, ['product_id' => $product->id]);

        return $detail;
    }

    // ------------------------------------------------------------------
    // Batches: quarantine / release / traceability
    // ------------------------------------------------------------------

    public function batchesQuery(Tenant $tenant, User $actor, array $filters = []): \Illuminate\Database\Eloquent\Builder
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.view');
        $query = Batch::where('tenant_id', $tenant->id)->with(['product', 'supplier', 'recall']);
        if (! empty($filters['product_id'])) {
            $query->where('product_id', (int) $filters['product_id']);
        }
        if (! empty($filters['status'])) {
            if ($filters['status'] === Batch::EXPIRED) {
                $query->whereDate('expiry_date', '<', now()->toDateString());
            } else {
                $query->where('status', $filters['status']);
            }
        }
        if (! empty($filters['search'])) {
            $query->where('batch_number', 'like', '%'.trim((string) $filters['search']).'%');
        }

        return $query->orderBy('expiry_date')->orderBy('batch_number');
    }

    /** Total stock for a batch across branches/warehouses, from the ledger only. */
    public function batchStock(Batch $batch, ?int $branchId = null): array
    {
        $query = StockBalance::where('tenant_id', $batch->tenant_id)->where('batch_id', $batch->id);
        if ($branchId) {
            $query->where('branch_id', $branchId);
        }
        $rows = $query->get();

        return [
            'quantity' => (float) $rows->sum('quantity'),
            'reserved' => (float) $rows->sum('reserved_quantity'),
            'available' => (float) $rows->sum(fn ($r) => (float) $r->quantity - (float) $r->reserved_quantity),
            'by_branch' => $rows->groupBy('branch_id')->map(fn ($g) => ['quantity' => (float) $g->sum('quantity'), 'available' => (float) $g->sum(fn ($r) => (float) $r->quantity - (float) $r->reserved_quantity)])->all(),
        ];
    }

    public function quarantineBatch(Batch $batch, User $actor, string $reason): Batch
    {
        $this->requirePharmacy($batch->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.batch.manage');
        if ($batch->status === Batch::RECALLED) {
            throw ValidationException::withMessages(['batch' => 'A recalled batch cannot be quarantined; complete the recall workflow instead.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A quarantine reason is required.']);
        }
        $batch->update([
            'status' => Batch::QUARANTINED, 'quarantined_by' => $actor->id,
            'quarantined_at' => now(), 'quarantine_reason' => $reason,
            'released_by' => null, 'released_at' => null,
        ]);
        AuditService::log('pharmacy.batch_quarantined', $batch->tenant_id, $actor, Batch::class, $batch->id, null, ['batch_number' => $batch->batch_number, 'reason' => $reason]);

        return $batch->fresh();
    }

    public function releaseBatch(Batch $batch, User $actor): Batch
    {
        $this->requirePharmacy($batch->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.batch.manage');
        if ($batch->status !== Batch::QUARANTINED) {
            throw ValidationException::withMessages(['batch' => 'Only a quarantined batch can be released.']);
        }
        if ($batch->isExpired()) {
            throw ValidationException::withMessages(['batch' => 'An expired batch cannot be released for sale.']);
        }
        $batch->update([
            'status' => Batch::ACTIVE, 'released_by' => $actor->id, 'released_at' => now(),
            'quarantine_reason' => null,
        ]);
        AuditService::log('pharmacy.batch_released', $batch->tenant_id, $actor, Batch::class, $batch->id, null, ['batch_number' => $batch->batch_number]);

        return $batch->fresh();
    }

    /** Purchase, sale, return and transfer history for one batch, from stock movements and receipts. */
    public function batchTraceability(Batch $batch): array
    {
        $movements = StockMovement::where('tenant_id', $batch->tenant_id)->where('batch_id', $batch->id)
            ->with(['product'])->orderBy('created_at')->get();
        $purchases = \App\Models\PurchaseReceiptItem::where('tenant_id', $batch->tenant_id)->where('batch_id', $batch->id)
            ->with(['receipt.purchase.supplier'])->get();

        return [
            'batch' => $batch,
            'stock' => $this->batchStock($batch),
            'movements' => $movements,
            'purchases' => $purchases,
            'sales' => $movements->where('movement_type', StockMovement::SALE_OUT),
        ];
    }

    // ------------------------------------------------------------------
    // Prescriptions
    // ------------------------------------------------------------------

    public function nextReference(Tenant $tenant): string
    {
        $max = Prescription::where('tenant_id', $tenant->id)->lockForUpdate()->max('id') ?? 0;

        return 'RX-'.str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }

    public function createPrescription(Tenant $tenant, User $actor, array $data): Prescription
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.prescriptions.manage');
        BranchAccess::assertCanAccessBranch($actor, (int) ($data['branch_id'] ?? 0));
        if (trim((string) ($data['patient_name'] ?? '')) === '' || trim((string) ($data['prescriber_name'] ?? '')) === '') {
            throw ValidationException::withMessages(['prescription' => 'Patient name and prescribing professional name are required.']);
        }
        if (empty($data['items']) || ! is_array($data['items'])) {
            throw ValidationException::withMessages(['items' => 'At least one prescribed medicine is required.']);
        }
        $settings = $this->settings($tenant);

        return DB::transaction(function () use ($tenant, $actor, $data, $settings): Prescription {
            $prescription = Prescription::create([
                'tenant_id' => $tenant->id, 'branch_id' => (int) $data['branch_id'],
                'reference' => $this->nextReference($tenant),
                'patient_name' => trim((string) $data['patient_name']),
                'patient_contact' => $data['patient_contact'] ?? null,
                'prescriber_name' => trim((string) $data['prescriber_name']),
                'prescription_date' => $data['prescription_date'] ?? now()->toDateString(),
                'valid_until' => $data['valid_until'] ?? now()->addDays($settings['prescription_validity_days'])->toDateString(),
                'status' => Prescription::DRAFT, 'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);
            foreach ($data['items'] as $line) {
                $product = Product::where('tenant_id', $tenant->id)->findOrFail((int) $line['product_id']);
                if ((float) ($line['quantity_prescribed'] ?? 0) <= 0) {
                    throw ValidationException::withMessages(['items' => 'Prescribed quantity must be greater than zero.']);
                }
                PrescriptionItem::create([
                    'tenant_id' => $tenant->id, 'prescription_id' => $prescription->id,
                    'product_id' => $product->id,
                    'strength' => $line['strength'] ?? $product->strength,
                    'dosage_instructions' => $line['dosage_instructions'] ?? null,
                    'frequency' => $line['frequency'] ?? null,
                    'duration' => $line['duration'] ?? null,
                    'quantity_prescribed' => (float) $line['quantity_prescribed'],
                    'refills_allowed' => (int) ($line['refills_allowed'] ?? 0),
                ]);
            }
            AuditService::log('pharmacy.prescription_created', $tenant->id, $actor, Prescription::class, $prescription->id, null, ['reference' => $prescription->reference]);

            return $prescription;
        });
    }

    public function uploadPrescriptionAttachment(Prescription $prescription, User $actor, string $contents, string $fileName): Prescription
    {
        $this->requirePharmacy($prescription->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.prescriptions.manage');
        BranchAccess::assertCanAccessBranch($actor, $prescription->branch_id);
        // Upload guard (Phase 10 hardening): prescriptions are scans or
        // photos, served back as octet-stream downloads. Reject anything
        // else and anything over 5 MiB before it reaches private storage.
        if (strlen($contents) > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['attachment' => 'Prescription attachment must not exceed 5 MB.']);
        }
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            throw ValidationException::withMessages(['attachment' => 'Prescription attachment must be a PDF or image file.']);
        }
        $path = 'pharmacy-prescriptions/'.$prescription->tenant_id.'/'.$prescription->id.'/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);
        Storage::disk('local')->put($path, $contents);
        $prescription->update(['attachment_path' => $path, 'attachment_name' => $fileName]);
        AuditService::log('pharmacy.prescription_attachment_uploaded', $prescription->tenant_id, $actor, Prescription::class, $prescription->id, null, ['reference' => $prescription->reference]);

        return $prescription->fresh();
    }

    public function attachmentContents(Prescription $prescription, User $actor): string
    {
        $this->requirePharmacy($prescription->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.prescriptions.view');
        BranchAccess::assertCanAccessBranch($actor, $prescription->branch_id);
        if ($prescription->tenant_id !== $actor->tenant_id && ! $actor->isPlatformAdmin()) {
            throw new AuthorizationException('This prescription belongs to another business.');
        }
        if (! $prescription->attachment_path) {
            throw ValidationException::withMessages(['attachment' => 'This prescription has no attachment.']);
        }

        return Storage::disk('local')->get($prescription->attachment_path);
    }

    public function submitPrescription(Prescription $prescription, User $actor): Prescription
    {
        $this->requirePharmacy($prescription->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.prescriptions.manage');
        if ($prescription->status !== Prescription::DRAFT) {
            throw ValidationException::withMessages(['status' => 'Only a draft prescription can be submitted.']);
        }
        $prescription->update(['status' => Prescription::SUBMITTED]);
        AuditService::log('pharmacy.prescription_submitted', $prescription->tenant_id, $actor, Prescription::class, $prescription->id, null, ['reference' => $prescription->reference]);

        return $prescription->fresh();
    }

    /** Verification is an explicit authorized act; an uploaded file alone never validates a prescription. */
    public function verifyPrescription(Prescription $prescription, User $actor): Prescription
    {
        $this->requirePharmacy($prescription->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.prescriptions.manage');
        if (! in_array($prescription->status, [Prescription::SUBMITTED, Prescription::DRAFT], true)) {
            throw ValidationException::withMessages(['status' => 'Only a draft or submitted prescription can be verified.']);
        }
        if ($prescription->isExpiredByDate()) {
            throw ValidationException::withMessages(['status' => 'This prescription has passed its validity date and cannot be verified.']);
        }

        return DB::transaction(function () use ($prescription, $actor): Prescription {
            $prescription->items()->update(['verification_status' => 'verified', 'verified_by' => $actor->id, 'verified_at' => now()]);
            $prescription->update(['status' => Prescription::VERIFIED, 'verified_by' => $actor->id, 'verified_at' => now()]);
            AuditService::log('pharmacy.prescription_verified', $prescription->tenant_id, $actor, Prescription::class, $prescription->id, null, ['reference' => $prescription->reference]);

            return $prescription->fresh();
        });
    }

    public function rejectPrescription(Prescription $prescription, User $actor, string $reason): Prescription
    {
        $this->requirePharmacy($prescription->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.prescriptions.manage');
        if (! in_array($prescription->status, [Prescription::DRAFT, Prescription::SUBMITTED], true)) {
            throw ValidationException::withMessages(['status' => 'Only a draft or submitted prescription can be rejected.']);
        }
        $prescription->update(['status' => Prescription::REJECTED, 'rejection_reason' => $reason]);
        AuditService::log('pharmacy.prescription_rejected', $prescription->tenant_id, $actor, Prescription::class, $prescription->id, null, ['reference' => $prescription->reference, 'reason' => $reason]);

        return $prescription->fresh();
    }

    public function cancelPrescription(Prescription $prescription, User $actor): Prescription
    {
        $this->requirePharmacy($prescription->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.prescriptions.manage');
        if ($prescription->status === Prescription::FULLY_DISPENSED) {
            throw ValidationException::withMessages(['status' => 'A fully dispensed prescription cannot be cancelled.']);
        }
        $prescription->update(['status' => Prescription::CANCELLED, 'cancelled_by' => $actor->id, 'cancelled_at' => now()]);
        AuditService::log('pharmacy.prescription_cancelled', $prescription->tenant_id, $actor, Prescription::class, $prescription->id, null, ['reference' => $prescription->reference]);

        return $prescription->fresh();
    }

    /** Recompute partially/fully dispensed from item quantities. Called after dispensing and returns. */
    public function refreshPrescriptionStatus(Prescription $prescription): Prescription
    {
        $prescription->load('items');
        if (! in_array($prescription->status, [Prescription::VERIFIED, Prescription::PARTIALLY_DISPENSED, Prescription::FULLY_DISPENSED], true)) {
            return $prescription;
        }
        $anyDispensed = $prescription->items->some(fn ($i) => (float) $i->quantity_dispensed > 0);
        $allDispensed = $prescription->items->every(fn ($i) => $i->isFullyDispensed());
        $status = $allDispensed ? Prescription::FULLY_DISPENSED : ($anyDispensed ? Prescription::PARTIALLY_DISPENSED : Prescription::VERIFIED);
        if ($status !== $prescription->status) {
            $prescription->update(['status' => $status]);
        }

        return $prescription->fresh();
    }

    public function prescriptionsQuery(Tenant $tenant, User $actor, array $filters = []): \Illuminate\Database\Eloquent\Builder
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.prescriptions.view');
        $query = Prescription::where('tenant_id', $tenant->id)->with(['items.product', 'branch']);
        if (! $actor->canManageTenant()) {
            $query->whereIn('branch_id', $actor->accessibleBranchIds());
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(fn ($q) => $q->where('reference', 'like', $search)->orWhere('patient_name', 'like', $search));
        }

        return $query->orderByDesc('id');
    }

    // ------------------------------------------------------------------
    // Sale integration gates (called from SaleService)
    // ------------------------------------------------------------------

    /**
     * Authoritative prescription gate for checkout: prescription-required
     * products may only sell against a verified, in-date prescription
     * with remaining quantity. $data carries prescription_id and
     * per-line prescription_item_id choices aligned with draft lines.
     * Locks prescription items so two concurrent checkouts cannot
     * over-dispense the same quantity.
     */
    public function assertPrescriptionLinks(Tenant $tenant, \App\Models\Sale $sale, array $data, array $resolvedLines): void
    {
        $rxItems = array_filter($resolvedLines, fn ($r) => (bool) ($r['item']->product->requires_prescription ?? false));
        if ($rxItems === []) {
            return;
        }
        // Without a linked prescription record, the pre-existing
        // tenant-setting rule (prescription_ref string) applies.
        // A linked prescription is validated authoritatively here.
        $prescriptionId = (int) ($data['prescription_id'] ?? 0);
        if ($prescriptionId <= 0) {
            return;
        }
        $prescription = Prescription::where('tenant_id', $tenant->id)->findOrFail($prescriptionId);
        if (! $prescription->canDispense()) {
            throw ValidationException::withMessages(['prescription' => 'The linked prescription is not verified, has expired, or can no longer be dispensed.']);
        }
        $sale->update(['prescription_id' => $prescription->id]);
        foreach ($rxItems as $index => $resolved) {
            $item = $resolved['item'];
            $choice = $data['lines'][$index] ?? [];
            $linkId = (int) ($choice['prescription_item_id'] ?? 0);
            if ($linkId <= 0) {
                throw ValidationException::withMessages(['prescription' => "Medicine {$item->product->name} needs a prescription item link."]);
            }
            $link = PrescriptionItem::where('tenant_id', $tenant->id)->where('prescription_id', $prescription->id)
                ->lockForUpdate()->findOrFail($linkId);
            if ((int) $link->product_id !== (int) $item->product_id) {
                throw ValidationException::withMessages(['prescription' => 'A prescription item does not match the medicine being sold.']);
            }
            if ((float) $link->remaining() + 0.0001 < (float) $item->base_quantity) {
                throw ValidationException::withMessages(['prescription' => "Prescription {$prescription->reference} has only {$link->remaining()} {$item->product->unitName()} of {$item->product->name} left to dispense."]);
            }
            $item->update(['prescription_item_id' => $link->id, 'prescription_ref' => $prescription->reference]);
        }
    }

    /** After a prescription-linked sale return, release the returned quantity back to the prescription. */
    public function releaseReturnedDispensing(SaleReturn $return, ?User $actor = null): void
    {
        $sale = $return->sale;
        if (! $sale || ! $sale->prescription_id) {
            return;
        }
        DB::transaction(function () use ($return, $sale): void {
            foreach ($return->items as $returnItem) {
                $saleItem = $returnItem->saleItem;
                if (! $saleItem || ! $saleItem->prescription_item_id) {
                    continue;
                }
                $link = PrescriptionItem::where('tenant_id', $return->tenant_id)->lockForUpdate()->find($saleItem->prescription_item_id);
                if (! $link) {
                    continue;
                }
                $released = min((float) $link->quantity_dispensed, (float) $returnItem->base_quantity);
                if ($released > 0) {
                    $link->decrement('quantity_dispensed', $released);
                }
            }
            $this->refreshPrescriptionStatus(Prescription::where('tenant_id', $return->tenant_id)->findOrFail($sale->prescription_id));
        });
        AuditService::log('pharmacy.dispensing_released_on_return', $return->tenant_id, $actor ?? auth()->user(), SaleReturn::class, $return->id, null, ['sale_id' => $sale->id]);
    }

    // ------------------------------------------------------------------
    // Batch recalls
    // ------------------------------------------------------------------

    public function createRecall(Tenant $tenant, User $actor, array $data): BatchRecall
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.recall.manage');
        if (trim((string) ($data['reason'] ?? '')) === '') {
            throw ValidationException::withMessages(['reason' => 'A recall reason is required.']);
        }
        $product = null;
        if (! empty($data['product_id'])) {
            $product = Product::where('tenant_id', $tenant->id)->findOrFail((int) $data['product_id']);
        }
        $batch = null;
        if (! empty($data['batch_id'])) {
            $batch = Batch::where('tenant_id', $tenant->id)->findOrFail((int) $data['batch_id']);
        }

        return DB::transaction(function () use ($tenant, $actor, $data, $product, $batch): BatchRecall {
            $max = BatchRecall::where('tenant_id', $tenant->id)->lockForUpdate()->max('id') ?? 0;
            $recall = BatchRecall::create([
                'tenant_id' => $tenant->id, 'reference' => 'RC-'.str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT),
                'manufacturer' => $data['manufacturer'] ?? $batch?->manufacturer ?? $product?->manufacturer,
                'product_id' => $product?->id, 'batch_number' => $data['batch_number'] ?? $batch?->batch_number,
                'batch_id' => $batch?->id, 'reason' => trim((string) $data['reason']),
                'severity' => $data['severity'] ?? 'medium',
                'recall_date' => $data['recall_date'] ?? now()->toDateString(),
                'source' => $data['source'] ?? null,
                'initiated_by' => $actor->id, 'status' => BatchRecall::DRAFT,
            ]);
            AuditService::log('pharmacy.recall_created', $tenant->id, $actor, BatchRecall::class, $recall->id, null, ['reference' => $recall->reference]);

            return $recall;
        });
    }

    public function submitRecall(BatchRecall $recall, User $actor): BatchRecall
    {
        $this->requirePharmacy($recall->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.recall.manage');
        if ($recall->status !== BatchRecall::DRAFT) {
            throw ValidationException::withMessages(['status' => 'Only a draft recall can be submitted.']);
        }
        $recall->update(['status' => BatchRecall::SUBMITTED]);
        AuditService::log('pharmacy.recall_submitted', $recall->tenant_id, $actor, BatchRecall::class, $recall->id, null, ['reference' => $recall->reference]);

        return $recall->fresh();
    }

    public function approveRecall(BatchRecall $recall, User $actor): BatchRecall
    {
        $this->requirePharmacy($recall->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.recall.manage');
        if ($recall->status !== BatchRecall::SUBMITTED) {
            throw ValidationException::withMessages(['status' => 'Only a submitted recall can be approved.']);
        }
        $recall->update(['status' => BatchRecall::APPROVED, 'approved_by' => $actor->id, 'approved_at' => now()]);
        AuditService::log('pharmacy.recall_approved', $recall->tenant_id, $actor, BatchRecall::class, $recall->id, null, ['reference' => $recall->reference]);

        return $recall->fresh();
    }

    /**
     * Activation blocks every matching batch across all branches and
     * warehouses, snapshots remaining stock and identifies historical
     * transactions. Batches are never deleted. No customer is contacted
     * automatically: affected sales are listed for manual follow-up.
     */
    public function activateRecall(BatchRecall $recall, User $actor): BatchRecall
    {
        $this->requirePharmacy($recall->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.recall.manage');
        if ($recall->status !== BatchRecall::APPROVED) {
            throw ValidationException::withMessages(['status' => 'Only an approved recall can be activated.']);
        }

        return DB::transaction(function () use ($recall, $actor): BatchRecall {
            $locked = BatchRecall::where('id', $recall->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === BatchRecall::ACTIVE) {
                return $locked;
            }
            $query = Batch::where('tenant_id', $locked->tenant_id);
            if ($locked->batch_id) {
                $query->where('id', $locked->batch_id);
            } else {
                if ($locked->product_id) {
                    $query->where('product_id', $locked->product_id);
                }
                if ($locked->batch_number) {
                    $query->where('batch_number', $locked->batch_number);
                }
            }
            $batches = $query->lockForUpdate()->get();
            if ($batches->isEmpty()) {
                throw ValidationException::withMessages(['recall' => 'No batches match this recall.']);
            }
            $snapshot = [];
            foreach ($batches as $batch) {
                $batch->update(['status' => Batch::RECALLED, 'recall_id' => $locked->id]);
                $stock = $this->batchStock($batch);
                $saleIds = StockMovement::where('tenant_id', $locked->tenant_id)->where('batch_id', $batch->id)
                    ->where('movement_type', StockMovement::SALE_OUT)->distinct()->pluck('reference_id')->all();
                $purchaseIds = \App\Models\PurchaseReceiptItem::where('tenant_id', $locked->tenant_id)->where('batch_id', $batch->id)
                    ->distinct()->pluck('purchase_receipt_id')->all();
                $snapshot[] = [
                    'batch_id' => $batch->id, 'batch_number' => $batch->batch_number,
                    'product_id' => $batch->product_id, 'stock' => $stock,
                    'sale_ids' => $saleIds, 'purchase_receipt_ids' => $purchaseIds,
                ];
            }
            $locked->update(['status' => BatchRecall::ACTIVE, 'affected_stock_snapshot' => $snapshot]);
            AuditService::log('pharmacy.recall_activated', $locked->tenant_id, $actor, BatchRecall::class, $locked->id, null, ['reference' => $locked->reference, 'batches' => count($snapshot)]);

            return $locked->fresh();
        });
    }

    public function completeRecall(BatchRecall $recall, User $actor): BatchRecall
    {
        $this->requirePharmacy($recall->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.recall.manage');
        if ($recall->status !== BatchRecall::ACTIVE) {
            throw ValidationException::withMessages(['status' => 'Only an active recall can be completed.']);
        }
        $recall->update(['status' => BatchRecall::COMPLETED, 'completed_at' => now()]);
        AuditService::log('pharmacy.recall_completed', $recall->tenant_id, $actor, BatchRecall::class, $recall->id, null, ['reference' => $recall->reference]);

        return $recall->fresh();
    }

    public function cancelRecall(BatchRecall $recall, User $actor): BatchRecall
    {
        $this->requirePharmacy($recall->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.recall.manage');
        if (! in_array($recall->status, [BatchRecall::DRAFT, BatchRecall::SUBMITTED, BatchRecall::APPROVED], true)) {
            throw ValidationException::withMessages(['status' => 'An active or completed recall cannot be cancelled; complete it instead.']);
        }
        $recall->update(['status' => BatchRecall::CANCELLED]);
        AuditService::log('pharmacy.recall_cancelled', $recall->tenant_id, $actor, BatchRecall::class, $recall->id, null, ['reference' => $recall->reference]);

        return $recall->fresh();
    }

    public function uploadRecallDocument(BatchRecall $recall, User $actor, string $contents, string $fileName): BatchRecall
    {
        $this->requirePharmacy($recall->tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.recall.manage');
        $path = 'pharmacy-recalls/'.$recall->tenant_id.'/'.$recall->id.'/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);
        Storage::disk('local')->put($path, $contents);
        $recall->update(['document_path' => $path, 'document_name' => $fileName]);
        AuditService::log('pharmacy.recall_document_uploaded', $recall->tenant_id, $actor, BatchRecall::class, $recall->id, null, ['reference' => $recall->reference]);

        return $recall->fresh();
    }

    // ------------------------------------------------------------------
    // Reports (tenant + branch scoped; quantities from the ledger)
    // ------------------------------------------------------------------

    private function branchScope(Tenant $tenant, User $actor, array $filters): array
    {
        if ($actor->canManageTenant()) {
            return ! empty($filters['branch_id']) ? [(int) $filters['branch_id']] : Branch::where('tenant_id', $tenant->id)->pluck('id')->all();
        }
        $ids = $actor->accessibleBranchIds();
        if (! empty($filters['branch_id'])) {
            $ids = array_values(array_intersect($ids, [(int) $filters['branch_id']]));
        }

        return $ids;
    }

    public function batchStockReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.reports');
        $branchIds = $this->branchScope($tenant, $actor, $filters);
        $rows = [];
        foreach ($this->batchesQuery($tenant, $actor, $filters)->get() as $batch) {
            $stock = $this->batchStock($batch);
            $branchQty = 0.0;
            $branchAvail = 0.0;
            foreach ($stock['by_branch'] as $branchId => $vals) {
                if (in_array((int) $branchId, $branchIds, true)) {
                    $branchQty += $vals['quantity'];
                    $branchAvail += $vals['available'];
                }
            }
            $rows[] = [
                'batch' => $batch, 'product' => $batch->product,
                'quantity' => $branchQty, 'available' => $branchAvail,
                'status' => $batch->effectiveStatus(),
                'usable' => $batch->isBlockedForSale() ? 0.0 : $branchAvail,
            ];
        }

        return $rows;
    }

    public function expiryReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.reports');
        $window = (int) ($filters['warning_days'] ?? $this->settings($tenant)['expiry_warning_days']);
        $today = now()->toDateString();
        $near = Batch::where('tenant_id', $tenant->id)->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', $today)
            ->whereDate('expiry_date', '<=', now()->addDays($window)->toDateString())
            ->with('product')->orderBy('expiry_date')->get();
        $expired = Batch::where('tenant_id', $tenant->id)->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', $today)->with('product')->orderBy('expiry_date')->get();
        $withStock = fn ($batches) => $batches->map(fn ($b) => ['batch' => $b, 'product' => $b->product, 'stock' => $this->batchStock($b)])->all();

        return ['window_days' => $window, 'near_expiry' => $withStock($near), 'expired' => $withStock($expired)];
    }

    public function blockedStockReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.reports');
        $map = fn ($status) => Batch::where('tenant_id', $tenant->id)->where('status', $status)->with('product')->orderBy('batch_number')->get()
            ->map(fn ($b) => ['batch' => $b, 'product' => $b->product, 'stock' => $this->batchStock($b)])->all();

        return ['recalled' => $map(Batch::RECALLED), 'quarantined' => $map(Batch::QUARANTINED)];
    }

    public function medicineSalesReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.reports');
        $branchIds = $this->branchScope($tenant, $actor, $filters);
        $query = \App\Models\SaleItem::where('tenant_id', $tenant->id)->whereHas('sale', fn ($q) => $q->where('status', \App\Models\Sale::COMPLETED)->whereIn('branch_id', $branchIds));
        if (! empty($filters['from'])) {
            $query->whereHas('sale', fn ($q) => $q->whereDate('sold_at', '>=', $filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->whereHas('sale', fn ($q) => $q->whereDate('sold_at', '<=', $filters['to']));
        }
        if (! empty($filters['product_id'])) {
            $query->where('product_id', (int) $filters['product_id']);
        }
        $items = $query->with(['product', 'sale'])->get();
        $rows = [];
        foreach ($items->groupBy('product_id') as $productId => $group) {
            $product = $group->first()->product;
            $qty = (float) $group->sum('base_quantity');
            $revenue = (float) $group->sum('line_total');
            $cogs = (float) $group->sum(fn ($i) => (float) $i->unit_cost * (float) $i->base_quantity);
            $rows[] = ['product' => $product, 'generic_name' => $product->generic_name, 'quantity' => $qty, 'revenue' => $revenue, 'cogs' => $cogs, 'gross_profit' => $revenue - $cogs];
        }

        return $rows;
    }

    public function genericSalesReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $rows = $this->medicineSalesReport($tenant, $actor, $filters);
        $grouped = [];
        foreach ($rows as $row) {
            $key = $row['generic_name'] ?: '(no generic name)';
            $grouped[$key] = $grouped[$key] ?? ['generic_name' => $key, 'quantity' => 0.0, 'revenue' => 0.0, 'cogs' => 0.0, 'gross_profit' => 0.0, 'products' => 0];
            $grouped[$key]['quantity'] += $row['quantity'];
            $grouped[$key]['revenue'] += $row['revenue'];
            $grouped[$key]['cogs'] += $row['cogs'];
            $grouped[$key]['gross_profit'] += $row['gross_profit'];
            $grouped[$key]['products']++;
        }

        return array_values($grouped);
    }

    public function dispensingReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.reports');
        $branchIds = $this->branchScope($tenant, $actor, $filters);
        $query = \App\Models\PrescriptionDispensing::where('tenant_id', $tenant->id)->whereIn('branch_id', $branchIds)
            ->with(['prescription', 'item.product', 'batch', 'sale']);
        if (! empty($filters['from'])) {
            $query->whereDate('dispensed_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('dispensed_at', '<=', $filters['to']);
        }

        return $query->orderByDesc('dispensed_at')->get()->all();
    }

    public function partialPrescriptionsReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.reports');
        return $this->prescriptionsQuery($tenant, $actor, $filters)
            ->where('status', Prescription::PARTIALLY_DISPENSED)->get()->all();
    }

    public function supplierMedicinePurchases(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.reports');
        $branchIds = $this->branchScope($tenant, $actor, $filters);
        $query = \App\Models\PurchaseReceiptItem::where('tenant_id', $tenant->id)
            ->whereHas('receipt.purchase', fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->with(['receipt.purchase.supplier', 'purchaseItem.product']);
        if (! empty($filters['from'])) {
            $query->whereHas('receipt', fn ($q) => $q->whereDate('received_at', '>=', $filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->whereHas('receipt', fn ($q) => $q->whereDate('received_at', '<=', $filters['to']));
        }

        return $query->orderByDesc('id')->get()->all();
    }

    public function quarantineAuditReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requirePharmacy($tenant, $actor);
        $this->requirePermission($actor, 'pharmacy.reports');
        $query = AuditLog::where('tenant_id', $tenant->id)
            ->whereIn('action', ['pharmacy.batch_quarantined', 'pharmacy.batch_released', 'pharmacy.recall_activated', 'pharmacy.recall_completed'])
            ->orderByDesc('id');
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        return $query->limit(200)->get()->all();
    }

    public function toCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
