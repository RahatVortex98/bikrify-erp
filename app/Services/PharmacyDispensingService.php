<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Prescription;
use App\Models\PrescriptionDispensing;
use App\Models\PrescriptionItem;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Prescription dispensing: a verified prescription's quantities are
 * sold through the existing POS checkout (SaleService) inside one
 * transaction, then dispensing records and remaining quantities are
 * updated. The sale's idempotency key prevents a retried submission
 * from deducting twice; the locked prescription items prevent two
 * concurrent dispensings from exceeding the permitted quantity.
 */
final class PharmacyDispensingService
{
    public function __construct(
        private PharmacyService $pharmacy,
        private SaleService $sales,
    ) {}

    /**
     * @param array $data branch_id, warehouse_id, customer_id?,
     *   idempotency_key?, payments?, lines: [{prescription_item_id,
     *   quantity (base units), batch_id?}]
     */
    public function dispense(Tenant $tenant, User $actor, Prescription $prescription, array $data): Sale
    {
        $this->pharmacy->requirePharmacy($tenant, $actor);
        $this->pharmacy->requirePermission($actor, 'pharmacy.dispense');
        BranchAccess::assertCanAccessBranch($actor, (int) ($data['branch_id'] ?? 0));
        BranchAccess::assertCanAccessWarehouse($actor, (int) ($data['warehouse_id'] ?? 0));
        if ((int) $prescription->branch_id !== (int) $data['branch_id']) {
            throw ValidationException::withMessages(['branch' => 'A prescription can only be dispensed from its own branch.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $prescription, $data): Sale {
            // A replayed idempotency key for an already-completed sale
            // returns that sale without re-validating the prescription
            // (which is fully dispensed by then) or recording twice.
            if (! empty($data['idempotency_key'])) {
                $replayed = Sale::where('tenant_id', $tenant->id)
                    ->where('idempotency_key', $data['idempotency_key'])
                    ->where('status', Sale::COMPLETED)->first();
                if ($replayed) {
                    return $replayed;
                }
            }
            $locked = Prescription::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($prescription->id);
            if (! $locked->canDispense()) {
                throw ValidationException::withMessages(['prescription' => 'This prescription is not verified, has expired, or can no longer be dispensed.']);
            }
            $lines = $data['lines'] ?? [];
            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => 'At least one medicine must be dispensed.']);
            }
            $saleLines = [];
            $links = [];
            foreach ($lines as $line) {
                $item = PrescriptionItem::where('tenant_id', $tenant->id)
                    ->where('prescription_id', $locked->id)
                    ->lockForUpdate()->findOrFail((int) $line['prescription_item_id']);
                $qty = (float) ($line['quantity'] ?? 0);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'Dispensed quantity must be greater than zero.']);
                }
                if ((float) $item->remaining() + 0.0001 < $qty) {
                    throw ValidationException::withMessages(['quantity' => "Only {$item->remaining()} {$item->product->unitName()} of {$item->product->name} remains on this prescription."]);
                }
                if (! empty($line['batch_id'])) {
                    $batch = Batch::where('tenant_id', $tenant->id)->findOrFail((int) $line['batch_id']);
                    if ($batch->isBlockedForSale()) {
                        throw ValidationException::withMessages(['batch' => "Batch {$batch->batch_number} cannot be dispensed (expired, quarantined or recalled)."]);
                    }
                    if ((int) $batch->product_id !== (int) $item->product_id) {
                        throw ValidationException::withMessages(['batch' => 'The selected batch does not belong to the prescribed medicine.']);
                    }
                }
                $links[] = $item;
                $saleLines[] = [
                    'product_id' => $item->product_id, 'variant_id' => 0,
                    'quantity' => $qty, 'unit_id' => $item->product->unit_id,
                    'batch_id' => (int) ($line['batch_id'] ?? 0),
                    'prescription_item_id' => $item->id,
                ];
            }

            $checkout = [
                'branch_id' => $data['branch_id'], 'warehouse_id' => $data['warehouse_id'],
                'lines' => $saleLines, 'prescription_id' => $locked->id,
                'payments' => $data['payments'] ?? [],
            ];
            if (! empty($data['customer_id'])) {
                $checkout['customer_id'] = $data['customer_id'];
            }
            if (! empty($data['idempotency_key'])) {
                $checkout['idempotency_key'] = $data['idempotency_key'];
            }
            $sale = $this->sales->checkout($tenant, $actor, $checkout);
            if ($sale->status === Sale::COMPLETED && ! empty($data['idempotency_key'])) {
                // A replayed idempotency key returns the already-completed
                // sale: dispensing records for it already exist.
                $already = PrescriptionDispensing::where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->exists();
                if ($already) {
                    return $sale;
                }
            }

            // Record dispensing per sale item, split by the batches the
            // ledger actually deducted (FEFO may split one item).
            $movements = StockMovement::where('tenant_id', $tenant->id)
                ->where('reference_type', Sale::class)->where('reference_id', $sale->id)
                ->where('movement_type', StockMovement::SALE_OUT)
                ->orderBy('id')->get();
            $queue = [];
            foreach ($movements as $movement) {
                $queue[$movement->product_id][] = ['batch_id' => (int) $movement->batch_id, 'qty' => abs((float) $movement->quantity)];
            }
            $sale->load('items');
            foreach ($sale->items as $index => $saleItem) {
                $item = $links[$index] ?? null;
                if (! $item) {
                    continue;
                }
                $remaining = (float) $saleItem->base_quantity;
                $pool = $queue[$saleItem->product_id] ?? [];
                $slices = [];
                foreach ($pool as $k => $slice) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $take = min($remaining, $slice['qty']);
                    $slices[] = ['batch_id' => $slice['batch_id'], 'qty' => $take];
                    $queue[$saleItem->product_id][$k]['qty'] -= $take;
                    $remaining -= $take;
                }
                if ($remaining > 0.0001) {
                    $slices[] = ['batch_id' => 0, 'qty' => $remaining];
                }
                foreach ($slices as $slice) {
                    PrescriptionDispensing::create([
                        'tenant_id' => $tenant->id, 'prescription_id' => $locked->id,
                        'prescription_item_id' => $item->id, 'sale_id' => $sale->id,
                        'sale_item_id' => $saleItem->id,
                        'batch_id' => $slice['batch_id'] > 0 ? $slice['batch_id'] : null,
                        'quantity' => $slice['qty'], 'branch_id' => $sale->branch_id,
                        'dispensed_by' => $actor->id, 'dispensed_at' => now(),
                    ]);
                }
                $item->increment('quantity_dispensed', (float) $saleItem->base_quantity);
            }
            $this->pharmacy->refreshPrescriptionStatus($locked);
            AuditService::log('pharmacy.dispensed', $tenant->id, $actor, Prescription::class, $locked->id, null, [
                'reference' => $locked->reference, 'invoice_no' => $sale->invoice_no,
            ]);

            return $sale;
        });
    }
}
