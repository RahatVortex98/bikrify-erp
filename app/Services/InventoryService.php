<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SerialNumber;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockBalance;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The stock ledger. Every quantity change goes through here, inside a
 * database transaction, writing an immutable stock_movements row and
 * updating stock_balances under a row lock.
 *
 * Rules enforced here (never only in the UI):
 * - branch/warehouse authorization via BranchAccess;
 * - stock can never go below zero (available = on-hand minus reserved);
 * - expired batches can never be sold or transferred out (FEFO allocation
 *   skips them; explicit sale/transfer from an expired batch is rejected);
 * - FEFO: outbound stock without an explicit batch is allocated from the
 *   earliest-expiring batch first; unbatched stock is used last;
 * - opening stock may be recorded only once per balance key;
 * - duplicate submissions are ignored via idempotency keys;
 * - movements are never updated or deleted — corrections are new movements.
 */
final class InventoryService
{
    public function __construct(private EntitlementService $entitlements) {}

    // ------------------------------------------------------------------
    // Resolution helpers (all tenant-scoped)
    // ------------------------------------------------------------------

    public function resolveProduct(Tenant $tenant, int $productId): Product
    {
        return Product::where('tenant_id', $tenant->id)->findOrFail($productId);
    }

    public function resolveVariant(Tenant $tenant, Product $product, int $variantId): ?ProductVariant
    {
        if ($variantId <= 0) {
            return null;
        }

        return ProductVariant::where('tenant_id', $tenant->id)
            ->where('product_id', $product->id)->findOrFail($variantId);
    }

    /**
     * Resolve a batch by id, or create one from batch_number data.
     * Returns 0 when the product does not track batches and none was given.
     */
    public function resolveBatch(Tenant $tenant, Product $product, int $variantId, array $line): int
    {
        $batchId = (int) ($line['batch_id'] ?? 0);
        $number = trim((string) ($line['batch_number'] ?? ''));
        if (! $product->track_batch && ($batchId > 0 || $number !== '')) {
            throw ValidationException::withMessages(['batch' => 'This product does not track batches.']);
        }
        if ($batchId > 0) {
            $batch = Batch::where('tenant_id', $tenant->id)
                ->where('product_id', $product->id)->findOrFail($batchId);
            if ((int) $batch->variant_id !== $variantId) {
                throw ValidationException::withMessages(['batch' => 'The selected batch does not belong to this variant.']);
            }

            return $batch->id;
        }

        $number = trim((string) ($line['batch_number'] ?? ''));
        if ($number === '') {
            if ($product->track_batch) {
                throw ValidationException::withMessages(['batch' => 'This product tracks batches — a batch number is required.']);
            }

            return 0;
        }

        $existing = Batch::where('tenant_id', $tenant->id)
            ->where('product_id', $product->id)
            ->where('variant_id', $variantId)
            ->where('batch_number', $number)->first();

        if ($existing) {
            return $existing->id;
        }

        if (! empty($line['manufacture_date']) && ! empty($line['expiry_date'])
            && $line['expiry_date'] < $line['manufacture_date']) {
            throw ValidationException::withMessages(['batch' => 'Expiry date cannot be before the manufacture date.']);
        }

        $batch = Batch::create([
            'tenant_id' => $tenant->id, 'product_id' => $product->id, 'variant_id' => $variantId,
            'batch_number' => $number,
            'supplier_id' => $line['supplier_id'] ?? null,
            'manufacture_date' => $line['manufacture_date'] ?? null,
            'expiry_date' => $line['expiry_date'] ?? null,
            'cost_price' => $line['unit_cost'] ?? 0,
            'notes' => $line['batch_notes'] ?? null,
            'manufacturer' => $line['manufacturer'] ?? $product->manufacturer ?? null,
            'status' => in_array($line['batch_status'] ?? null, [Batch::ACTIVE, Batch::QUARANTINED, Batch::RECALLED], true) ? $line['batch_status'] : Batch::ACTIVE,
        ]);

        return $batch->id;
    }

    public function batch(int $batchId): ?Batch
    {
        return $batchId > 0 ? Batch::find($batchId) : null;
    }

    /** @throws ValidationException when the batch is expired, quarantined or recalled. */
    public function assertBatchUsable(?Batch $batch, string $movementType): void
    {
        if (! $batch) {
            return;
        }
        // Write-offs and reconciliations may remove expired stock; sales,
        // transfers and production issues may never move it as usable stock.
        if (in_array($movementType, [StockMovement::SALE_OUT, StockMovement::TRANSFER_OUT, StockMovement::PRODUCTION_OUT], true)) {
            $verb = $movementType === StockMovement::PRODUCTION_OUT ? 'issued to production' : 'sold or transferred';
            if ($batch->isExpired()) {
                throw ValidationException::withMessages(['batch' => "Batch {$batch->batch_number} expired on {$batch->expiry_date->toDateString()} and cannot be {$verb}."]);
            }
            if ($batch->status === Batch::QUARANTINED) {
                throw ValidationException::withMessages(['batch' => "Batch {$batch->batch_number} is quarantined and cannot be {$verb}."]);
            }
            if ($batch->status === Batch::RECALLED) {
                throw ValidationException::withMessages(['batch' => "Batch {$batch->batch_number} has been recalled and cannot be {$verb}."]);
            }
        }
    }

    // ------------------------------------------------------------------
    // Balances
    // ------------------------------------------------------------------

    public function balanceForUpdate(Tenant $tenant, int $branchId, int $warehouseId, int $productId, int $variantId, int $batchId): StockBalance
    {
        return StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branchId)->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)->where('variant_id', $variantId)->where('batch_id', $batchId)
            ->lockForUpdate()
            ->first() ?? StockBalance::create([
                'tenant_id' => $tenant->id, 'branch_id' => $branchId, 'warehouse_id' => $warehouseId,
                'product_id' => $productId, 'variant_id' => $variantId, 'batch_id' => $batchId,
                'quantity' => 0, 'reserved_quantity' => 0, 'average_cost' => 0,
            ]);
    }

    public function availableQuantity(Tenant $tenant, int $branchId, int $warehouseId, int $productId, int $variantId = 0, int $batchId = 0): float
    {
        $query = StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branchId)->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)->where('variant_id', $variantId);
        if ($batchId > 0) {
            $query->where('batch_id', $batchId);
        }

        return (float) $query->sum(DB::raw('quantity - reserved_quantity'));
    }

    /** FEFO allocation: earliest-expiring usable batch first, unbatched stock last. Expired, quarantined and recalled batches are never allocated. */
    public function fefoAllocations(Tenant $tenant, int $branchId, int $warehouseId, Product $product, int $variantId, float $quantity): array
    {
        $balances = StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branchId)->where('warehouse_id', $warehouseId)
            ->where('product_id', $product->id)->where('variant_id', $variantId)
            ->whereRaw('quantity - reserved_quantity > 0')
            ->with('batch')->get()
            ->sortBy(function (StockBalance $balance) {
                if ($balance->batch_id === 0 || ! $balance->batch) {
                    return [2, '9999-12-31'];
                }
                if ($balance->batch->isBlockedForSale()) {
                    return [3, '9999-12-31'];
                }

                return [1, $balance->batch->expiry_date?->toDateString() ?? '9999-12-31'];
            })->values();

        $allocations = [];
        $remaining = $quantity;
        foreach ($balances as $balance) {
            if ($remaining <= 0) {
                break;
            }
            if ($balance->batch && $balance->batch->isBlockedForSale()) {
                continue;
            }
            $take = min($remaining, $balance->availableQuantity());
            if ($take > 0) {
                $allocations[] = ['batch_id' => $balance->batch_id, 'quantity' => $take, 'unit_cost' => (float) $balance->average_cost];
                $remaining -= $take;
            }
        }

        if ($remaining > 0.0001) {
            throw ValidationException::withMessages(['quantity' => 'Not enough usable stock. Expired batches are excluded from saleable stock.']);
        }

        return $allocations;
    }

    // ------------------------------------------------------------------
    // Core stock operations
    // ------------------------------------------------------------------

    /**
     * Record opening stock. Each balance key may receive opening stock once.
     * Lines: product_id, variant_id?, batch fields?, quantity, unit_cost?, serials?[]
     */
    public function openingStock(Tenant $tenant, User $actor, array $payload): array
    {
        BranchAccess::assertCanAccessBranch($actor, (int) $payload['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $payload['warehouse_id']);

        return DB::transaction(function () use ($tenant, $actor, $payload) {
            if (! empty($payload['idempotency_key'])) {
                $existing = $this->movementsForKey($tenant, $payload['idempotency_key']);
                if ($existing->isNotEmpty()) {
                    return $existing->all();
                }
            }

            $movements = [];
            foreach ($payload['lines'] as $i => $line) {
                $key = ! empty($payload['idempotency_key']) ? $payload['idempotency_key'].':line:'.$i : null;
                $movements[] = $this->applyInbound($tenant, $actor, $payload, $line, StockMovement::OPENING, $key, true);
            }

            AuditService::log('inventory.opening_stock', $tenant->id, $actor, null, null, null, [
                'branch_id' => $payload['branch_id'], 'warehouse_id' => $payload['warehouse_id'],
                'lines' => count($payload['lines']),
            ]);

            return $movements;
        });
    }

    /** Stock in (purchase / return). Lines share the opening-stock shape. */
    public function stockIn(Tenant $tenant, User $actor, array $payload): array
    {
        BranchAccess::assertCanAccessBranch($actor, (int) $payload['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $payload['warehouse_id']);
        $type = $payload['movement_type'] ?? StockMovement::PURCHASE_IN;
        if (! in_array($type, [StockMovement::PURCHASE_IN, StockMovement::RETURN_IN, StockMovement::PRODUCTION_IN, StockMovement::PRODUCTION_RETURN], true)) {
            $type = StockMovement::PURCHASE_IN;
        }

        return DB::transaction(function () use ($tenant, $actor, $payload, $type) {
            if (! empty($payload['idempotency_key'])) {
                $existing = $this->movementsForKey($tenant, $payload['idempotency_key']);
                if ($existing->isNotEmpty()) {
                    return $existing->all();
                }
            }

            $movements = [];
            foreach ($payload['lines'] as $i => $line) {
                $key = ! empty($payload['idempotency_key']) ? $payload['idempotency_key'].':line:'.$i : null;
                $movements[] = $this->applyInbound($tenant, $actor, $payload, $line, $type, $key, false);
            }

            AuditService::log('inventory.stock_in', $tenant->id, $actor, null, null, null, [
                'branch_id' => $payload['branch_id'], 'type' => $type, 'lines' => count($payload['lines']),
            ]);

            return $movements;
        });
    }

    /**
     * Stock out (sale / damage write-off / purchase return to supplier).
     * Without an explicit batch, FEFO allocates across batches. Lines share
     * the inbound shape; serials are required for serial-tracked products.
     *
     * Negative stock: when $payload['allow_negative_stock'] is true (only
     * ever set by the sales checkout path from the tenant setting),
     * products that track neither batches nor serials may go negative —
     * the movement history still records every unit. Batch-tracked and
     * serial-tracked products can never bypass their allocation rules.
     */
    public function stockOut(Tenant $tenant, User $actor, array $payload): array
    {
        BranchAccess::assertCanAccessBranch($actor, (int) $payload['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $payload['warehouse_id']);
        $type = $payload['movement_type'] ?? StockMovement::SALE_OUT;
        if (! in_array($type, [StockMovement::SALE_OUT, StockMovement::DAMAGE_OUT, StockMovement::RETURN_OUT, StockMovement::PRODUCTION_OUT], true)) {
            $type = StockMovement::SALE_OUT;
        }
        $allowNegative = (bool) ($payload['allow_negative_stock'] ?? false);

        return DB::transaction(function () use ($tenant, $actor, $payload, $type, $allowNegative) {
            if (! empty($payload['idempotency_key'])) {
                $existing = $this->movementsForKey($tenant, $payload['idempotency_key']);
                if ($existing->isNotEmpty()) {
                    return $existing->all();
                }
            }

            $movements = [];
            foreach ($payload['lines'] as $i => $line) {
                $key = ! empty($payload['idempotency_key']) ? $payload['idempotency_key'].':line:'.$i : null;
                $movements = array_merge($movements, $this->applyOutbound($tenant, $actor, $payload, $line, $type, $key, $allowNegative));
            }

            AuditService::log('inventory.stock_out', $tenant->id, $actor, null, null, null, [
                'branch_id' => $payload['branch_id'], 'type' => $type, 'lines' => count($payload['lines']),
            ]);

            return $movements;
        });
    }

    // ------------------------------------------------------------------
    // Movement application (inside a transaction)
    // ------------------------------------------------------------------

    private function applyInbound(Tenant $tenant, User $actor, array $payload, array $line, string $type, ?string $idempotencyKey, bool $isOpening): StockMovement
    {
        $product = $this->resolveProduct($tenant, (int) $line['product_id']);
        $variantId = (int) ($line['variant_id'] ?? 0);
        $this->resolveVariant($tenant, $product, $variantId);
        $quantity = (float) $line['quantity'];
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be greater than zero.']);
        }
        $unitCost = (float) ($line['unit_cost'] ?? $product->purchase_price);
        if ($unitCost < 0) {
            throw ValidationException::withMessages(['unit_cost' => 'Unit cost cannot be negative.']);
        }

        $batchId = $this->resolveBatch($tenant, $product, $variantId, $line);
        $batch = $this->batch($batchId);
        // Expired inbound stock is rejected, except for sale-cancellation
        // reversals (allow_expired_inbound), where goods return to stock
        // unsellable — FEFO will never allocate them again.
        if ($batch && $batch->isExpired() && empty($payload['allow_expired_inbound'])) {
            throw ValidationException::withMessages(['batch' => "Batch {$batch->batch_number} is already expired and cannot receive stock."]);
        }

        $branchId = (int) $payload['branch_id'];
        $warehouseId = (int) $payload['warehouse_id'];
        $balance = $this->balanceForUpdate($tenant, $branchId, $warehouseId, $product->id, $variantId, $batchId);

        if ($isOpening && StockMovement::where('tenant_id', $tenant->id)
            ->where('branch_id', $branchId)->where('warehouse_id', $warehouseId)
            ->where('product_id', $product->id)->where('variant_id', $variantId)->where('batch_id', $batchId)
            ->where('movement_type', StockMovement::OPENING)->exists()) {
            throw ValidationException::withMessages(['quantity' => 'Opening stock was already recorded for this product at this location. Use a stock adjustment for corrections.']);
        }

        $oldQty = (float) $balance->quantity;
        $newQty = $oldQty + $quantity;
        $balance->average_cost = $oldQty > 0
            ? (($oldQty * (float) $balance->average_cost) + ($quantity * $unitCost)) / $newQty
            : $unitCost;
        $balance->quantity = $newQty;
        $balance->save();

        $this->handleInboundSerials($tenant, $product, $variantId, $batchId, $line, $quantity, $branchId, $warehouseId, (bool) ($payload['reuse_serials'] ?? false));

        return $this->writeMovement($tenant, $actor, $branchId, $warehouseId, $product->id, $variantId, $batchId, $type, $quantity, $unitCost, $newQty, $line['reason'] ?? null, $idempotencyKey, $payload['reference_type'] ?? null, $payload['reference_id'] ?? null);
    }

    /** Returns one movement per FEFO allocation (usually one). */
    private function applyOutbound(Tenant $tenant, User $actor, array $payload, array $line, string $type, ?string $idempotencyKey, bool $allowNegative = false): array
    {
        $product = $this->resolveProduct($tenant, (int) $line['product_id']);
        $variantId = (int) ($line['variant_id'] ?? 0);
        $this->resolveVariant($tenant, $product, $variantId);
        $quantity = (float) $line['quantity'];
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be greater than zero.']);
        }

        $branchId = (int) $payload['branch_id'];
        $warehouseId = (int) $payload['warehouse_id'];

        $explicitBatch = (int) ($line['batch_id'] ?? 0) > 0 || trim((string) ($line['batch_number'] ?? '')) !== '';
        if ($explicitBatch) {
            $batchId = $this->resolveBatch($tenant, $product, $variantId, $line);
            $batch = $this->batch($batchId);
            // Authorized corrections may remove quarantined/expired stock
            // from the ledger (write-off semantics); ordinary issues may not.
            if (empty($payload['allow_blocked_batch'])) {
                $this->assertBatchUsable($batch, $type);
            }
            $allocations = [['batch_id' => $batchId, 'quantity' => $quantity, 'unit_cost' => null]];
        } elseif ($product->track_batch) {
            $allocations = $this->fefoAllocations($tenant, $branchId, $warehouseId, $product, $variantId, $quantity);
        } else {
            $allocations = [['batch_id' => 0, 'quantity' => $quantity, 'unit_cost' => null]];
        }

        $this->validateOutboundSerials($tenant, $product, $variantId, $line, $quantity, $branchId, $warehouseId);

        $movements = [];
        foreach ($allocations as $j => $allocation) {
            $balance = $this->balanceForUpdate($tenant, $branchId, $warehouseId, $product->id, $variantId, $allocation['batch_id']);
            // Negative stock is only ever permitted for plain products:
            // batch-tracked and serial-tracked products keep their rules.
            $canGoNegative = $allowNegative && ! $product->track_batch && ! $product->track_serial;
            if (! $canGoNegative && $balance->availableQuantity() < $allocation['quantity'] - 0.0001) {
                throw ValidationException::withMessages(['quantity' => 'Not enough available stock (some stock may be reserved).']);
            }
            $unitCost = $allocation['unit_cost'] ?? (float) $balance->average_cost;
            $balance->quantity = (float) $balance->quantity - $allocation['quantity'];
            $balance->save();

            $key = $idempotencyKey ? $idempotencyKey.':alloc:'.$j : null;
            $movements[] = $this->writeMovement($tenant, $actor, $branchId, $warehouseId, $product->id, $variantId, $allocation['batch_id'], $type, $allocation['quantity'], $unitCost, (float) $balance->quantity, $line['reason'] ?? null, $key, $payload['reference_type'] ?? null, $payload['reference_id'] ?? null);
        }

        $this->markSerialsSold($tenant, $product, $variantId, $line, $branchId, $warehouseId,
            $payload['serial_status'] ?? ($type === StockMovement::RETURN_OUT ? SerialNumber::RETURNED : SerialNumber::SOLD));

        return $movements;
    }

    private function writeMovement(Tenant $tenant, User $actor, int $branchId, int $warehouseId, int $productId, int $variantId, int $batchId, string $type, float $quantity, float $unitCost, float $balanceAfter, ?string $reason, ?string $idempotencyKey, ?string $referenceType, $referenceId): StockMovement
    {
        return StockMovement::create([
            'tenant_id' => $tenant->id, 'branch_id' => $branchId, 'warehouse_id' => $warehouseId,
            'product_id' => $productId, 'variant_id' => $variantId, 'batch_id' => $batchId,
            'movement_type' => $type, 'reference_type' => $referenceType, 'reference_id' => $referenceId,
            'quantity' => $quantity, 'unit_cost' => $unitCost,
            'total_cost' => round($quantity * $unitCost, 2),
            'balance_after' => $balanceAfter, 'reason' => $reason,
            'performed_by' => $actor->id, 'idempotency_key' => $idempotencyKey,
            'created_at' => now(),
        ]);
    }

    private function movementsForKey(Tenant $tenant, string $key)
    {
        return StockMovement::where('tenant_id', $tenant->id)
            ->where(function ($q) use ($key) {
                $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key.':%');
            })->get();
    }

    // ------------------------------------------------------------------
    // Serial numbers
    // ------------------------------------------------------------------

    private function handleInboundSerials(Tenant $tenant, Product $product, int $variantId, int $batchId, array $line, float $quantity, int $branchId, int $warehouseId, bool $reuseSerials = false): void
    {
        $serials = $line['serials'] ?? [];
        if (! $product->track_serial) {
            return;
        }
        if (count($serials) !== (int) $quantity || (float) (int) $quantity !== $quantity) {
            throw ValidationException::withMessages(['serials' => 'Serial-tracked products need exactly one serial number per unit.']);
        }
        $clean = array_map(fn ($s) => trim((string) $s), $serials);
        if (count(array_unique($clean)) !== count($clean) || in_array('', $clean, true)) {
            throw ValidationException::withMessages(['serials' => 'Serial numbers must be unique and non-empty.']);
        }

        if ($reuseSerials) {
            // Restocking a sale return: the serials must already exist as
            // sold units of this product/variant; flip them back in stock.
            $found = SerialNumber::where('tenant_id', $tenant->id)->where('product_id', $product->id)
                ->where('variant_id', $variantId)->where('status', SerialNumber::SOLD)
                ->whereIn('serial_number', $clean)->count();
            if ($found !== count($clean)) {
                throw ValidationException::withMessages(['serials' => 'One or more serial numbers were not sold units of this product and cannot be restocked.']);
            }
            SerialNumber::where('tenant_id', $tenant->id)->where('product_id', $product->id)
                ->where('variant_id', $variantId)->whereIn('serial_number', $clean)
                ->update(['status' => SerialNumber::IN_STOCK, 'branch_id' => $branchId, 'warehouse_id' => $warehouseId, 'sold_at' => null]);

            return;
        }

        $dupes = SerialNumber::where('tenant_id', $tenant->id)->where('product_id', $product->id)
            ->whereIn('serial_number', $clean)->exists();
        if ($dupes) {
            throw ValidationException::withMessages(['serials' => 'One or more serial numbers already exist for this product.']);
        }
        $warrantyExpires = $product->warranty_months ? now()->addMonths($product->warranty_months) : null;
        foreach ($clean as $serial) {
            SerialNumber::create([
                'tenant_id' => $tenant->id, 'product_id' => $product->id, 'variant_id' => $variantId,
                'batch_id' => $batchId, 'serial_number' => $serial, 'status' => SerialNumber::IN_STOCK,
                'branch_id' => $branchId, 'warehouse_id' => $warehouseId, 'warranty_expires_at' => $warrantyExpires,
            ]);
        }
    }

    private function validateOutboundSerials(Tenant $tenant, Product $product, int $variantId, array $line, float $quantity, int $branchId, int $warehouseId): void
    {
        if (! $product->track_serial) {
            return;
        }
        $serials = array_map(fn ($s) => trim((string) $s), $line['serials'] ?? []);
        if (count($serials) !== (int) $quantity) {
            throw ValidationException::withMessages(['serials' => 'Serial-tracked products need exactly one serial number per unit sold.']);
        }
        $found = SerialNumber::where('tenant_id', $tenant->id)->where('product_id', $product->id)
            ->where('variant_id', $variantId)->where('status', SerialNumber::IN_STOCK)
            ->where('branch_id', $branchId)->where('warehouse_id', $warehouseId)
            ->whereIn('serial_number', $serials)->count();
        if ($found !== count($serials)) {
            throw ValidationException::withMessages(['serials' => 'One or more serial numbers are not in stock at this location.']);
        }
    }

    private function markSerialsSold(Tenant $tenant, Product $product, int $variantId, array $line, int $branchId, int $warehouseId, string $status = SerialNumber::SOLD): void
    {
        if (! $product->track_serial) {
            return;
        }
        $serials = array_map(fn ($s) => trim((string) $s), $line['serials'] ?? []);
        SerialNumber::where('tenant_id', $tenant->id)->where('product_id', $product->id)
            ->where('variant_id', $variantId)->where('branch_id', $branchId)->where('warehouse_id', $warehouseId)
            ->whereIn('serial_number', $serials)
            ->update(['status' => $status, 'sold_at' => now()]);
    }

    // ------------------------------------------------------------------
    // Reservations (foundation for POS / sales holds)
    // ------------------------------------------------------------------

    public function reserve(Tenant $tenant, User $actor, array $data): StockReservation
    {
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['warehouse_id']);

        return DB::transaction(function () use ($tenant, $actor, $data) {
            $product = $this->resolveProduct($tenant, (int) $data['product_id']);
            $variantId = (int) ($data['variant_id'] ?? 0);
            $batchId = (int) ($data['batch_id'] ?? 0);
            $quantity = (float) $data['quantity'];
            if ($quantity <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Reservation quantity must be greater than zero.']);
            }
            $balance = $this->balanceForUpdate($tenant, (int) $data['branch_id'], (int) $data['warehouse_id'], $product->id, $variantId, $batchId);
            if ($balance->availableQuantity() < $quantity - 0.0001) {
                throw ValidationException::withMessages(['quantity' => 'Not enough available stock to reserve.']);
            }
            $balance->reserved_quantity = (float) $balance->reserved_quantity + $quantity;
            $balance->save();

            return StockReservation::create([
                'tenant_id' => $tenant->id, 'branch_id' => $data['branch_id'], 'warehouse_id' => $data['warehouse_id'],
                'product_id' => $product->id, 'variant_id' => $variantId, 'batch_id' => $batchId,
                'quantity' => $quantity, 'reference_type' => $data['reference_type'] ?? null,
                'reference_id' => $data['reference_id'] ?? null, 'status' => 'active',
                'expires_at' => $data['expires_at'] ?? null, 'created_by' => $actor->id,
            ]);
        });
    }

    public function releaseReservation(StockReservation $reservation, string $status = 'released'): void
    {
        if ($reservation->status !== 'active') {
            return;
        }
        DB::transaction(function () use ($reservation, $status) {
            $balance = $this->balanceForUpdate(
                $reservation->tenant, (int) $reservation->branch_id, (int) $reservation->warehouse_id,
                (int) $reservation->product_id, (int) $reservation->variant_id, (int) $reservation->batch_id
            );
            $balance->reserved_quantity = max(0, (float) $balance->reserved_quantity - (float) $reservation->quantity);
            $balance->save();
            $reservation->update(['status' => $status]);
        });
    }

    // ------------------------------------------------------------------
    // Transfers
    // ------------------------------------------------------------------

    public function createTransfer(Tenant $tenant, User $actor, array $data): StockTransfer
    {
        $this->requireFeature($tenant, 'inventory.transfers');
        BranchAccess::assertCanAccessBranch($actor, (int) $data['from_branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['from_warehouse_id']);
        BranchAccess::assertCanAccessBranch($actor, (int) $data['to_branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['to_warehouse_id']);
        if ((int) $data['from_branch_id'] === (int) $data['to_branch_id'] && (int) $data['from_warehouse_id'] === (int) $data['to_warehouse_id']) {
            throw ValidationException::withMessages(['transfer' => 'Source and destination locations must differ.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $data) {
            $transfer = StockTransfer::create([
                'tenant_id' => $tenant->id, 'reference' => 'TEMP',
                'from_branch_id' => $data['from_branch_id'], 'from_warehouse_id' => $data['from_warehouse_id'],
                'to_branch_id' => $data['to_branch_id'], 'to_warehouse_id' => $data['to_warehouse_id'],
                'status' => 'draft', 'requested_by' => $actor->id, 'notes' => $data['notes'] ?? null,
            ]);
            $transfer->update(['reference' => 'TRF-'.str_pad((string) $transfer->id, 6, '0', STR_PAD_LEFT)]);

            foreach ($data['lines'] as $line) {
                $product = $this->resolveProduct($tenant, (int) $line['product_id']);
                $variantId = (int) ($line['variant_id'] ?? 0);
                $this->resolveVariant($tenant, $product, $variantId);
                $batchId = $this->resolveBatch($tenant, $product, $variantId, $line);
                if ((float) ($line['quantity'] ?? 0) <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'Transfer quantities must be greater than zero.']);
                }
                StockTransferItem::create([
                    'stock_transfer_id' => $transfer->id, 'product_id' => $product->id,
                    'variant_id' => $variantId, 'batch_id' => $batchId, 'quantity' => $line['quantity'],
                ]);
            }

            AuditService::log('inventory.transfer_created', $tenant->id, $actor, StockTransfer::class, $transfer->id, null, ['reference' => $transfer->reference]);

            return $transfer;
        });
    }

    public function approveTransfer(StockTransfer $transfer, User $actor): StockTransfer
    {
        $this->requireFeature($transfer->tenant, 'inventory.transfers');
        BranchAccess::assertCanAccessBranch($actor, (int) $transfer->from_branch_id);
        if ($transfer->status !== 'draft') {
            throw ValidationException::withMessages(['transfer' => 'Only draft transfers can be approved.']);
        }

        return DB::transaction(function () use ($transfer, $actor) {
            // Row lock + re-check: the status gate above runs before the
            // transaction, so two concurrent approvals could both reserve
            // the same stock. The loser now sees in_transit and returns
            // the approved transfer instead of reserving twice.
            $transfer = StockTransfer::where('tenant_id', $transfer->tenant_id)->lockForUpdate()->findOrFail($transfer->id);
            if ($transfer->status === 'in_transit') {
                return $transfer;
            }
            if ($transfer->status !== 'draft') {
                throw ValidationException::withMessages(['transfer' => 'Only draft transfers can be approved.']);
            }
            foreach ($transfer->items as $item) {
                $product = $this->resolveProduct($transfer->tenant, (int) $item->product_id);
                $this->assertBatchUsable($this->batch((int) $item->batch_id), StockMovement::TRANSFER_OUT);
                $this->reserve($transfer->tenant, $actor, [
                    'branch_id' => $transfer->from_branch_id, 'warehouse_id' => $transfer->from_warehouse_id,
                    'product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'batch_id' => $item->batch_id,
                    'quantity' => $item->quantity, 'reference_type' => StockTransfer::class, 'reference_id' => $transfer->id,
                ]);
                if ($product->track_serial) {
                    // Serials move with the transfer; reserve them at approval.
                    $serials = SerialNumber::where('tenant_id', $transfer->tenant_id)
                        ->where('product_id', $item->product_id)->where('variant_id', $item->variant_id)
                        ->when((int) $item->batch_id > 0, fn ($q) => $q->where('batch_id', $item->batch_id))
                        ->where('status', SerialNumber::IN_STOCK)
                        ->where('branch_id', $transfer->from_branch_id)->where('warehouse_id', $transfer->from_warehouse_id)
                        ->limit((int) $item->quantity)->get();
                    if ($serials->count() < (int) $item->quantity) {
                        throw ValidationException::withMessages(['quantity' => 'Not enough serialized units in stock at the source.']);
                    }
                    $serials->each->update(['status' => SerialNumber::RESERVED]);
                }
            }
            $transfer->update(['status' => 'in_transit', 'approved_by' => $actor->id]);
            AuditService::log('inventory.transfer_approved', $transfer->tenant_id, $actor, StockTransfer::class, $transfer->id, null, ['reference' => $transfer->reference]);

            return $transfer->fresh();
        });
    }

    public function completeTransfer(StockTransfer $transfer, User $actor): StockTransfer
    {
        $this->requireFeature($transfer->tenant, 'inventory.transfers');
        BranchAccess::assertCanAccessBranch($actor, (int) $transfer->to_branch_id);
        if ($transfer->status !== 'in_transit') {
            throw ValidationException::withMessages(['transfer' => 'Only approved (in-transit) transfers can be completed.']);
        }

        return DB::transaction(function () use ($transfer, $actor) {
            // Row lock + re-check: the status gate above runs before the
            // transaction, so two concurrent completions could both post
            // the transfer legs and move stock twice. The loser now sees
            // the completed transfer and returns it.
            $transfer = StockTransfer::where('tenant_id', $transfer->tenant_id)->lockForUpdate()->findOrFail($transfer->id);
            if ($transfer->status === 'completed') {
                return $transfer->fresh();
            }
            if ($transfer->status !== 'in_transit') {
                throw ValidationException::withMessages(['transfer' => 'Only approved (in-transit) transfers can be completed.']);
            }
            foreach ($transfer->items as $item) {
                $tenant = $transfer->tenant;
                $product = $this->resolveProduct($tenant, (int) $item->product_id);
                $qty = (float) $item->quantity;

                // Release the source reservation, then post both ledger legs.
                $reservation = StockReservation::where('tenant_id', $tenant->id)
                    ->where('reference_type', StockTransfer::class)->where('reference_id', $transfer->id)
                    ->where('product_id', $item->product_id)->where('variant_id', $item->variant_id)->where('batch_id', $item->batch_id)
                    ->where('status', 'active')->first();
                if ($reservation) {
                    $this->releaseReservation($reservation, 'fulfilled');
                }

                $source = $this->balanceForUpdate($tenant, (int) $transfer->from_branch_id, (int) $transfer->from_warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id);
                if ((float) $source->quantity < $qty - 0.0001) {
                    throw ValidationException::withMessages(['quantity' => 'Source stock changed since approval; the transfer can no longer be completed.']);
                }
                $unitCost = (float) $source->average_cost;
                $source->quantity = (float) $source->quantity - $qty;
                $source->save();
                $this->writeMovement($tenant, $actor, (int) $transfer->from_branch_id, (int) $transfer->from_warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id, StockMovement::TRANSFER_OUT, $qty, $unitCost, (float) $source->quantity, 'Transfer '.$transfer->reference, 'transfer:'.$transfer->id.':out:'.$item->id, StockTransfer::class, $transfer->id);

                $dest = $this->balanceForUpdate($tenant, (int) $transfer->to_branch_id, (int) $transfer->to_warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id);
                $oldQty = (float) $dest->quantity;
                $dest->average_cost = $oldQty > 0 ? (($oldQty * (float) $dest->average_cost) + ($qty * $unitCost)) / ($oldQty + $qty) : $unitCost;
                $dest->quantity = $oldQty + $qty;
                $dest->save();
                $this->writeMovement($tenant, $actor, (int) $transfer->to_branch_id, (int) $transfer->to_warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id, StockMovement::TRANSFER_IN, $qty, $unitCost, (float) $dest->quantity, 'Transfer '.$transfer->reference, 'transfer:'.$transfer->id.':in:'.$item->id, StockTransfer::class, $transfer->id);

                if ($product->track_serial) {
                    SerialNumber::where('tenant_id', $tenant->id)->where('product_id', $item->product_id)
                        ->where('variant_id', $item->variant_id)
                        ->when((int) $item->batch_id > 0, fn ($q) => $q->where('batch_id', $item->batch_id))
                        ->where('status', SerialNumber::RESERVED)
                        ->where('branch_id', $transfer->from_branch_id)->where('warehouse_id', $transfer->from_warehouse_id)
                        ->limit((int) $qty)
                        ->update(['status' => SerialNumber::IN_STOCK, 'branch_id' => $transfer->to_branch_id, 'warehouse_id' => $transfer->to_warehouse_id]);
                }

                $item->update(['received_quantity' => $qty]);
            }
            $transfer->update(['status' => 'completed', 'completed_by' => $actor->id]);
            AuditService::log('inventory.transfer_completed', $transfer->tenant_id, $actor, StockTransfer::class, $transfer->id, null, ['reference' => $transfer->reference]);

            return $transfer->fresh();
        });
    }

    public function cancelTransfer(StockTransfer $transfer, User $actor): StockTransfer
    {
        $this->requireFeature($transfer->tenant, 'inventory.transfers');
        if (! in_array($transfer->status, ['draft', 'in_transit'], true)) {
            throw ValidationException::withMessages(['transfer' => 'Only draft or in-transit transfers can be cancelled.']);
        }

        return DB::transaction(function () use ($transfer, $actor) {
            StockReservation::where('tenant_id', $transfer->tenant_id)
                ->where('reference_type', StockTransfer::class)->where('reference_id', $transfer->id)
                ->where('status', 'active')->get()->each(fn ($r) => $this->releaseReservation($r));
            SerialNumber::where('tenant_id', $transfer->tenant_id)->where('status', SerialNumber::RESERVED)
                ->whereIn('product_id', $transfer->items->pluck('product_id')->all())
                ->where('branch_id', $transfer->from_branch_id)->where('warehouse_id', $transfer->from_warehouse_id)
                ->update(['status' => SerialNumber::IN_STOCK]);
            $transfer->update(['status' => 'cancelled']);
            AuditService::log('inventory.transfer_cancelled', $transfer->tenant_id, $actor, StockTransfer::class, $transfer->id, null, ['reference' => $transfer->reference]);

            return $transfer->fresh();
        });
    }

    // ------------------------------------------------------------------
    // Adjustments
    // ------------------------------------------------------------------

    public function createAdjustment(Tenant $tenant, User $actor, array $data): StockAdjustment
    {
        $this->requireFeature($tenant, 'inventory.adjustments');
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['warehouse_id']);

        return DB::transaction(function () use ($tenant, $actor, $data) {
            $adjustment = StockAdjustment::create([
                'tenant_id' => $tenant->id, 'reference' => 'TEMP',
                'branch_id' => $data['branch_id'], 'warehouse_id' => $data['warehouse_id'],
                'status' => 'draft', 'reason' => $data['reason'] ?? null, 'requested_by' => $actor->id,
            ]);
            $adjustment->update(['reference' => 'ADJ-'.str_pad((string) $adjustment->id, 6, '0', STR_PAD_LEFT)]);

            foreach ($data['lines'] as $line) {
                $product = $this->resolveProduct($tenant, (int) $line['product_id']);
                $variantId = (int) ($line['variant_id'] ?? 0);
                $this->resolveVariant($tenant, $product, $variantId);
                $batchId = $this->resolveBatch($tenant, $product, $variantId, $line);
                if ((float) ($line['quantity_change'] ?? 0) === 0.0) {
                    throw ValidationException::withMessages(['quantity_change' => 'Adjustment quantities cannot be zero.']);
                }
                StockAdjustmentItem::create([
                    'stock_adjustment_id' => $adjustment->id, 'product_id' => $product->id,
                    'variant_id' => $variantId, 'batch_id' => $batchId,
                    'quantity_change' => $line['quantity_change'],
                    'unit_cost' => $line['unit_cost'] ?? 0,
                    'reason' => $line['reason'] ?? null,
                ]);
            }

            AuditService::log('inventory.adjustment_created', $tenant->id, $actor, StockAdjustment::class, $adjustment->id, null, ['reference' => $adjustment->reference]);

            return $adjustment;
        });
    }

    public function approveAdjustment(StockAdjustment $adjustment, User $actor): StockAdjustment
    {
        $this->requireFeature($adjustment->tenant, 'inventory.adjustments');
        BranchAccess::assertCanAccessBranch($actor, (int) $adjustment->branch_id);
        if ($adjustment->status !== 'draft') {
            throw ValidationException::withMessages(['adjustment' => 'Only draft adjustments can be approved.']);
        }

        return DB::transaction(function () use ($adjustment, $actor) {
            $tenant = $adjustment->tenant;
            foreach ($adjustment->items as $item) {
                $change = (float) $item->quantity_change;
                $balance = $this->balanceForUpdate($tenant, (int) $adjustment->branch_id, (int) $adjustment->warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id);
                if ($change > 0) {
                    $unitCost = (float) $item->unit_cost > 0 ? (float) $item->unit_cost : (float) $balance->average_cost;
                    $oldQty = (float) $balance->quantity;
                    $balance->average_cost = $oldQty > 0 ? (($oldQty * (float) $balance->average_cost) + ($change * $unitCost)) / ($oldQty + $change) : $unitCost;
                    $balance->quantity = $oldQty + $change;
                    $balance->save();
                    $this->writeMovement($tenant, $actor, (int) $adjustment->branch_id, (int) $adjustment->warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id, StockMovement::ADJUSTMENT_IN, $change, $unitCost, (float) $balance->quantity, $item->reason ?? $adjustment->reason, 'adjustment:'.$adjustment->id.':in:'.$item->id, StockAdjustment::class, $adjustment->id);
                } else {
                    $out = abs($change);
                    if ($balance->availableQuantity() < $out - 0.0001) {
                        throw ValidationException::withMessages(['quantity_change' => 'Adjustment would take stock below zero.']);
                    }
                    $unitCost = (float) $balance->average_cost;
                    $balance->quantity = (float) $balance->quantity - $out;
                    $balance->save();
                    $this->writeMovement($tenant, $actor, (int) $adjustment->branch_id, (int) $adjustment->warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id, StockMovement::ADJUSTMENT_OUT, $out, $unitCost, (float) $balance->quantity, $item->reason ?? $adjustment->reason, 'adjustment:'.$adjustment->id.':out:'.$item->id, StockAdjustment::class, $adjustment->id);
                }
            }
            $adjustment->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            AuditService::log('inventory.adjustment_approved', $tenant->id, $actor, StockAdjustment::class, $adjustment->id, null, ['reference' => $adjustment->reference]);

            return $adjustment->fresh();
        });
    }

    public function cancelAdjustment(StockAdjustment $adjustment, User $actor): StockAdjustment
    {
        if ($adjustment->status !== 'draft') {
            throw ValidationException::withMessages(['adjustment' => 'Only draft adjustments can be cancelled.']);
        }
        $adjustment->update(['status' => 'cancelled']);
        AuditService::log('inventory.adjustment_cancelled', $adjustment->tenant_id, $actor, StockAdjustment::class, $adjustment->id, null, ['reference' => $adjustment->reference]);

        return $adjustment->fresh();
    }

    // ------------------------------------------------------------------
    // Stock counts
    // ------------------------------------------------------------------

    public function createCount(Tenant $tenant, User $actor, array $data): StockCount
    {
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['warehouse_id']);

        return DB::transaction(function () use ($tenant, $actor, $data) {
            $count = StockCount::create([
                'tenant_id' => $tenant->id, 'reference' => 'TEMP',
                'branch_id' => $data['branch_id'], 'warehouse_id' => $data['warehouse_id'],
                'status' => 'draft', 'counted_by' => $actor->id, 'notes' => $data['notes'] ?? null,
            ]);
            $count->update(['reference' => 'CNT-'.str_pad((string) $count->id, 6, '0', STR_PAD_LEFT)]);

            foreach ($data['lines'] as $line) {
                $product = $this->resolveProduct($tenant, (int) $line['product_id']);
                $variantId = (int) ($line['variant_id'] ?? 0);
                $this->resolveVariant($tenant, $product, $variantId);
                $batchId = $this->resolveBatch($tenant, $product, $variantId, $line);
                $balance = StockBalance::where('tenant_id', $tenant->id)
                    ->where('branch_id', $data['branch_id'])->where('warehouse_id', $data['warehouse_id'])
                    ->where('product_id', $product->id)->where('variant_id', $variantId)->where('batch_id', $batchId)->first();
                StockCountItem::create([
                    'stock_count_id' => $count->id, 'product_id' => $product->id,
                    'variant_id' => $variantId, 'batch_id' => $batchId,
                    'system_quantity' => $balance ? (float) $balance->quantity : 0,
                    'counted_quantity' => $line['counted_quantity'] ?? null,
                    'unit_cost' => $line['unit_cost'] ?? ($balance ? (float) $balance->average_cost : 0),
                ]);
            }

            AuditService::log('inventory.count_created', $tenant->id, $actor, StockCount::class, $count->id, null, ['reference' => $count->reference]);

            return $count;
        });
    }

    public function completeCount(StockCount $count, User $actor, array $countedQuantities): StockCount
    {
        BranchAccess::assertCanAccessBranch($actor, (int) $count->branch_id);
        if ($count->status !== 'draft') {
            throw ValidationException::withMessages(['count' => 'Only draft counts can be completed.']);
        }

        return DB::transaction(function () use ($count, $actor, $countedQuantities) {
            $tenant = $count->tenant;
            foreach ($count->items as $item) {
                if (! array_key_exists($item->id, $countedQuantities)) {
                    throw ValidationException::withMessages(['count' => 'Every counted line needs a counted quantity before completion.']);
                }
                $counted = (float) $countedQuantities[$item->id];
                if ($counted < 0) {
                    throw ValidationException::withMessages(['count' => 'Counted quantities cannot be negative.']);
                }
                $item->update(['counted_quantity' => $counted]);
                $variance = $counted - (float) $item->system_quantity;
                if ($variance === 0.0) {
                    continue;
                }
                $balance = $this->balanceForUpdate($tenant, (int) $count->branch_id, (int) $count->warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id);
                if ($variance > 0) {
                    $unitCost = (float) $item->unit_cost > 0 ? (float) $item->unit_cost : (float) $balance->average_cost;
                    $oldQty = (float) $balance->quantity;
                    $balance->average_cost = $oldQty > 0 ? (($oldQty * (float) $balance->average_cost) + ($variance * $unitCost)) / ($oldQty + $variance) : $unitCost;
                    $balance->quantity = $oldQty + $variance;
                    $balance->save();
                    $this->writeMovement($tenant, $actor, (int) $count->branch_id, (int) $count->warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id, StockMovement::COUNT_IN, $variance, $unitCost, (float) $balance->quantity, 'Stock count '.$count->reference, 'count:'.$count->id.':in:'.$item->id, StockCount::class, $count->id);
                } else {
                    $out = abs($variance);
                    if ((float) $balance->quantity < $out - 0.0001) {
                        throw ValidationException::withMessages(['count' => 'Counted quantity is below zero after movements since the count started. Re-count this location.']);
                    }
                    $unitCost = (float) $balance->average_cost;
                    $balance->quantity = (float) $balance->quantity - $out;
                    $balance->save();
                    $this->writeMovement($tenant, $actor, (int) $count->branch_id, (int) $count->warehouse_id, (int) $item->product_id, (int) $item->variant_id, (int) $item->batch_id, StockMovement::COUNT_OUT, $out, $unitCost, (float) $balance->quantity, 'Stock count '.$count->reference, 'count:'.$count->id.':out:'.$item->id, StockCount::class, $count->id);
                }
            }
            $count->update(['status' => 'completed', 'approved_by' => $actor->id]);
            AuditService::log('inventory.count_completed', $tenant->id, $actor, StockCount::class, $count->id, null, ['reference' => $count->reference]);

            return $count->fresh();
        });
    }

    public function cancelCount(StockCount $count, User $actor): StockCount
    {
        if ($count->status !== 'draft') {
            throw ValidationException::withMessages(['count' => 'Only draft counts can be cancelled.']);
        }
        $count->update(['status' => 'cancelled']);
        AuditService::log('inventory.count_cancelled', $count->tenant_id, $actor, StockCount::class, $count->id, null, ['reference' => $count->reference]);

        return $count->fresh();
    }

    // ------------------------------------------------------------------
    // Reporting queries (eager-loaded, no N+1)
    // ------------------------------------------------------------------

    public function movementHistoryQuery(Tenant $tenant, array $filters = []): Builder
    {
        $query = StockMovement::where('tenant_id', $tenant->id)
            ->with(['product', 'variant', 'batch', 'branch', 'warehouse', 'performer'])
            ->orderByDesc('created_at')->orderByDesc('id');

        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', $filters['branch_id']);
        }
        if (! empty($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }
        if (! empty($filters['movement_type'])) {
            $query->where('movement_type', $filters['movement_type']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        return $query;
    }

    /** Weighted-average-cost valuation. */
    public function valuation(Tenant $tenant, ?int $branchId = null): array
    {
        $query = StockBalance::where('tenant_id', $tenant->id);
        if ($branchId) {
            $query->where('branch_id', $branchId);
        }
        $total = (float) $query->sum(DB::raw('quantity * average_cost'));

        // Aggregate in SQL: the previous implementation hydrated every
        // balance row (with its product) and grouped in PHP, which took
        // 1.86s and ~118 MB peak for 10k balances in verification.
        $lines = StockBalance::where('stock_balances.tenant_id', $tenant->id)
            ->when($branchId, fn ($q) => $q->where('stock_balances.branch_id', $branchId))
            ->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->selectRaw('products.name as product_name, SUM(stock_balances.quantity) as quantity, SUM(stock_balances.quantity * stock_balances.average_cost) as value')
            ->groupBy('stock_balances.product_id', 'products.name')
            ->orderBy('products.name')
            ->get()
            ->map(fn ($row) => [
                'product' => $row->product_name,
                'quantity' => (float) $row->quantity,
                'value' => round((float) $row->value, 2),
            ])->values()->all();

        return ['total_value' => round($total, 2), 'lines' => $lines];
    }

    public function lowStock(Tenant $tenant, ?int $branchId = null)
    {
        return StockBalance::where('tenant_id', $tenant->id)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with(['product', 'variant', 'batch', 'branch', 'warehouse'])
            ->get()
            ->filter(function (StockBalance $balance) {
                $threshold = $balance->variant_id > 0 && $balance->variant
                    ? max((float) $balance->variant->reorder_level, (float) $balance->variant->min_stock)
                    : max((float) $balance->product->reorder_level, (float) $balance->product->min_stock);

                return $threshold > 0 && (float) $balance->quantity <= $threshold;
            })->values();
    }

    /** Expired batches that still hold stock. */
    public function expiredStock(Tenant $tenant, ?int $branchId = null)
    {
        return StockBalance::where('tenant_id', $tenant->id)
            ->where('batch_id', '>', 0)->where('quantity', '>', 0)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with(['product', 'variant', 'batch', 'branch', 'warehouse'])
            ->get()
            ->filter(fn (StockBalance $b) => $b->batch && $b->batch->isExpired())
            ->values();
    }

    private function requireFeature(Tenant $tenant, string $feature): void
    {
        if (! $this->entitlements->featureEnabled($tenant, $feature)) {
            throw ValidationException::withMessages(['feature' => 'This feature is not included in your package. Please upgrade.']);
        }
    }
}
