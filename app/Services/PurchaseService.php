<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders, goods receipt, returns to supplier and payments.
 *
 * Stock is never written directly here: receipts post purchase_in and
 * returns post return_out through InventoryService, inside the same
 * database transaction as the purchase records, so the ledger and the
 * purchase history can never disagree. All quantities, money and
 * idempotency rules are enforced in this service, never only in the UI.
 */
final class PurchaseService
{
    public function __construct(
        private EntitlementService $entitlements,
        private InventoryService $inventory,
        private AccountingPostingService $posting,
    ) {}

    // ------------------------------------------------------------------
    // Resolution
    // ------------------------------------------------------------------

    public function resolvePurchase(Tenant $tenant, int $purchaseId): Purchase
    {
        return Purchase::where('tenant_id', $tenant->id)->findOrFail($purchaseId);
    }

    private function requirePurchasesModule(Tenant $tenant): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'purchases')) {
            throw new AuthorizationException('The purchases module is not enabled for this subscription.');
        }
    }

    private function requireSuppliersModule(Tenant $tenant): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'suppliers')) {
            throw new AuthorizationException('The suppliers module is not enabled for this subscription.');
        }
    }

    // ------------------------------------------------------------------
    // Purchase orders
    // ------------------------------------------------------------------

    /** @throws ValidationException|AuthorizationException */
    public function createPurchase(Tenant $tenant, User $actor, array $data): Purchase
    {
        $this->requirePurchasesModule($tenant);
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['warehouse_id']);

        return DB::transaction(function () use ($tenant, $actor, $data) {
            if (! empty($data['idempotency_key'])) {
                $existing = Purchase::where('tenant_id', $tenant->id)
                    ->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            $supplier = Supplier::where('tenant_id', $tenant->id)->findOrFail((int) $data['supplier_id']);
            $lines = $this->validatedLines($tenant, $data['lines'] ?? []);
            $totals = $this->totals($lines);

            $purchase = Purchase::create([
                'tenant_id' => $tenant->id, 'supplier_id' => $supplier->id,
                'branch_id' => (int) $data['branch_id'], 'warehouse_id' => (int) $data['warehouse_id'],
                'reference' => $this->nextReference($tenant, $data['reference'] ?? null, Purchase::class, 'PO'),
                'status' => Purchase::DRAFT,
                'order_date' => $data['order_date'] ?? now()->toDateString(),
                'expected_date' => $data['expected_date'] ?? null,
                'notes' => $data['notes'] ?? null, 'created_by' => $actor->id,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                ...$totals,
            ]);

            foreach ($lines as $line) {
                PurchaseItem::create(['tenant_id' => $tenant->id, 'purchase_id' => $purchase->id, ...$line]);
            }

            AuditService::log('purchase.created', $tenant->id, $actor, Purchase::class, $purchase->id, null, [
                'reference' => $purchase->reference, 'supplier_id' => $supplier->id, 'grand_total' => (float) $purchase->grand_total,
            ]);

            return $purchase->fresh();
        });
    }

    /** @throws ValidationException|AuthorizationException */
    public function updatePurchase(Purchase $purchase, User $actor, array $data): Purchase
    {
        $this->requirePurchasesModule($purchase->tenant);
        if (! $purchase->isEditable()) {
            throw ValidationException::withMessages(['purchase' => 'Only draft purchase orders can be edited.']);
        }
        BranchAccess::assertCanAccessBranch($actor, (int) ($data['branch_id'] ?? $purchase->branch_id));
        BranchAccess::assertCanAccessWarehouse($actor, (int) ($data['warehouse_id'] ?? $purchase->warehouse_id));

        return DB::transaction(function () use ($purchase, $actor, $data) {
            $before = $purchase->only(['reference', 'status', 'grand_total']);
            $supplier = Supplier::where('tenant_id', $purchase->tenant_id)->findOrFail((int) ($data['supplier_id'] ?? $purchase->supplier_id));
            $lines = $this->validatedLines($purchase->tenant, $data['lines'] ?? []);
            $totals = $this->totals($lines);

            $reference = $purchase->reference;
            if (! empty($data['reference']) && $data['reference'] !== $purchase->reference) {
                $reference = $this->nextReference($purchase->tenant, $data['reference'], Purchase::class, 'PO', $purchase->id);
            }

            $purchase->update([
                'supplier_id' => $supplier->id,
                'branch_id' => (int) ($data['branch_id'] ?? $purchase->branch_id),
                'warehouse_id' => (int) ($data['warehouse_id'] ?? $purchase->warehouse_id),
                'reference' => $reference,
                'order_date' => $data['order_date'] ?? $purchase->order_date,
                'expected_date' => $data['expected_date'] ?? $purchase->expected_date,
                'notes' => $data['notes'] ?? $purchase->notes,
                ...$totals,
            ]);
            $purchase->items()->delete();
            foreach ($lines as $line) {
                PurchaseItem::create(['tenant_id' => $purchase->tenant_id, 'purchase_id' => $purchase->id, ...$line]);
            }

            AuditService::log('purchase.updated', $purchase->tenant_id, $actor, Purchase::class, $purchase->id, $before, [
                'reference' => $purchase->reference, 'grand_total' => (float) $purchase->grand_total,
            ]);

            return $purchase->fresh();
        });
    }

    public function orderPurchase(Purchase $purchase, User $actor): Purchase
    {
        $this->requirePurchasesModule($purchase->tenant);
        if ($purchase->status !== Purchase::DRAFT) {
            throw ValidationException::withMessages(['purchase' => 'Only draft purchase orders can be placed.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $purchase->branch_id);

        return DB::transaction(function () use ($purchase, $actor) {
            $purchase->update(['status' => Purchase::ORDERED]);
            AuditService::log('purchase.ordered', $purchase->tenant_id, $actor, Purchase::class, $purchase->id, ['status' => Purchase::DRAFT], ['status' => Purchase::ORDERED, 'reference' => $purchase->reference]);

            return $purchase->fresh();
        });
    }

    public function cancelPurchase(Purchase $purchase, User $actor): Purchase
    {
        $this->requirePurchasesModule($purchase->tenant);
        if (! in_array($purchase->status, [Purchase::DRAFT, Purchase::ORDERED], true)) {
            throw ValidationException::withMessages(['purchase' => 'A purchase order with received goods cannot be cancelled. Return the goods instead.']);
        }
        if ($purchase->receipts()->exists()) {
            throw ValidationException::withMessages(['purchase' => 'This purchase order already has goods receipts and cannot be cancelled.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $purchase->branch_id);

        return DB::transaction(function () use ($purchase, $actor) {
            $before = $purchase->status;
            $purchase->update(['status' => Purchase::CANCELLED]);
            AuditService::log('purchase.cancelled', $purchase->tenant_id, $actor, Purchase::class, $purchase->id, ['status' => $before], ['status' => Purchase::CANCELLED, 'reference' => $purchase->reference]);

            return $purchase->fresh();
        });
    }

    public function deletePurchase(Purchase $purchase, User $actor): void
    {
        $this->requirePurchasesModule($purchase->tenant);
        if ($purchase->status !== Purchase::DRAFT || $purchase->receipts()->exists() || $purchase->payments()->exists() || $purchase->returns()->exists()) {
            throw ValidationException::withMessages(['purchase' => 'Only draft purchase orders with no activity can be deleted. Cancel it instead.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $purchase->branch_id);

        DB::transaction(function () use ($purchase, $actor) {
            $before = $purchase->only(['reference', 'grand_total']);
            $purchase->items()->delete();
            $purchase->delete();
            AuditService::log('purchase.deleted', $purchase->tenant_id, $actor, Purchase::class, $purchase->id, $before, null);
        });
    }

    // ------------------------------------------------------------------
    // Goods receipt — posts to the stock ledger
    // ------------------------------------------------------------------

    /**
     * Lines: purchase_item_id, quantity, batch_id?, batch_number?,
     * manufacture_date?, expiry_date?, serials?[], unit_cost?
     */
    public function receivePurchase(Purchase $purchase, User $actor, array $payload): PurchaseReceipt
    {
        $this->requirePurchasesModule($purchase->tenant);
        // Idempotency is checked before the status gate: a duplicate
        // submission of an already-posted receipt must return the original
        // receipt even though the order has since moved to "received".
        if (! empty($payload['idempotency_key'])) {
            $existing = PurchaseReceipt::where('tenant_id', $purchase->tenant_id)
                ->where('idempotency_key', $payload['idempotency_key'])->first();
            if ($existing) {
                return $existing;
            }
        }
        if (! $purchase->isReceivable()) {
            throw ValidationException::withMessages(['purchase' => 'This purchase order cannot receive goods in its current status.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $purchase->branch_id);
        BranchAccess::assertCanAccessWarehouse($actor, $purchase->warehouse_id);

        // Lock the purchase row so the in-transaction replay check below
        // sees a concurrent receipt that committed while this request
        // waited; retry deadlocks, and turn a residual unique-key race
        // into a replay of the winning receipt (catch at the end).
        try {
            return DB::transaction(function () use ($purchase, $actor, $payload) {
                $purchase = Purchase::where('tenant_id', $purchase->tenant_id)->lockForUpdate()->findOrFail($purchase->id);
                if (! empty($payload['idempotency_key'])) {
                    $existing = PurchaseReceipt::where('tenant_id', $purchase->tenant_id)
                        ->where('idempotency_key', $payload['idempotency_key'])->first();
                    if ($existing) {
                        return $existing;
                    }
                }

                $lines = $payload['lines'] ?? [];
                if ($lines === []) {
                    throw ValidationException::withMessages(['lines' => 'At least one receipt line is required.']);
                }

                // Resolve batches first (creates batch rows for new batch numbers),
                // so receipt items can record the exact batch each line landed in.
                $prepared = [];
                foreach ($lines as $line) {
                    $item = PurchaseItem::where('tenant_id', $purchase->tenant_id)
                        ->where('purchase_id', $purchase->id)->findOrFail((int) $line['purchase_item_id']);
                    $quantity = (float) ($line['quantity'] ?? 0);
                    if ($quantity <= 0) {
                        throw ValidationException::withMessages(['quantity' => 'Receipt quantity must be greater than zero.']);
                    }
                    if ($quantity > $item->remainingQuantity() + 0.0001) {
                        throw ValidationException::withMessages(['quantity' => "Cannot receive more than the remaining ordered quantity for {$item->product->name}."]);
                    }
                    $product = $this->inventory->resolveProduct($purchase->tenant, $item->product_id);
                    // Phase 8: expired goods cannot be received into stock.
                    // Batch numbers, manufacturer and manufacture date flow
                    // through to InventoryService::resolveBatch unchanged.
                    if (! empty($line['expiry_date']) && $line['expiry_date'] < now()->toDateString()) {
                        throw ValidationException::withMessages(['expiry_date' => "Batch for {$product->name} expired on {$line['expiry_date']} and cannot be received."]);
                    }
                    $batchLine = array_merge($line, ['supplier_id' => $purchase->supplier_id, 'unit_cost' => $line['unit_cost'] ?? $item->unit_cost]);
                    $batchId = $this->inventory->resolveBatch($purchase->tenant, $product, $item->variant_id, $batchLine);
                    $prepared[] = ['item' => $item, 'product' => $product, 'quantity' => $quantity, 'batch_id' => $batchId, 'line' => $line];
                }

                $receipt = PurchaseReceipt::create([
                    'tenant_id' => $purchase->tenant_id, 'purchase_id' => $purchase->id,
                    'branch_id' => $purchase->branch_id, 'warehouse_id' => $purchase->warehouse_id,
                    'receipt_no' => $this->nextReference($purchase->tenant, null, PurchaseReceipt::class, 'GRN'),
                    'received_at' => now(), 'received_by' => $actor->id,
                    'notes' => $payload['notes'] ?? null, 'idempotency_key' => $payload['idempotency_key'] ?? null,
                ]);

                $stockLines = [];
                foreach ($prepared as $row) {
                    PurchaseReceiptItem::create([
                        'tenant_id' => $purchase->tenant_id, 'purchase_receipt_id' => $receipt->id,
                        'purchase_item_id' => $row['item']->id, 'product_id' => $row['item']->product_id,
                        'variant_id' => $row['item']->variant_id, 'batch_id' => $row['batch_id'],
                        'quantity' => $row['quantity'], 'unit_cost' => $row['line']['unit_cost'] ?? $row['item']->unit_cost,
                        'serial_numbers' => $row['line']['serials'] ?? null,
                    ]);
                    $stockLines[] = [
                        'product_id' => $row['item']->product_id, 'variant_id' => $row['item']->variant_id,
                        'batch_id' => $row['batch_id'], 'batch_number' => $row['line']['batch_number'] ?? null,
                        'manufacture_date' => $row['line']['manufacture_date'] ?? null,
                        'expiry_date' => $row['line']['expiry_date'] ?? null,
                        'supplier_id' => $purchase->supplier_id,
                        'quantity' => $row['quantity'], 'unit_cost' => $row['line']['unit_cost'] ?? $row['item']->unit_cost,
                        'serials' => $row['line']['serials'] ?? [],
                        'reason' => 'Goods received: '.$purchase->reference,
                    ];
                }

                $this->inventory->stockIn($purchase->tenant, $actor, [
                    'branch_id' => $purchase->branch_id, 'warehouse_id' => $purchase->warehouse_id,
                    'movement_type' => StockMovement::PURCHASE_IN,
                    'reference_type' => PurchaseReceipt::class, 'reference_id' => $receipt->id,
                    'idempotency_key' => ! empty($payload['idempotency_key']) ? $payload['idempotency_key'].':stock' : null,
                    'lines' => $stockLines,
                ]);

                foreach ($prepared as $row) {
                    $row['item']->increment('received_quantity', $row['quantity']);
                }
                $this->refreshStatus($purchase);

                // Accounting: Dr Inventory / Cr Accounts Payable, in the
                // same transaction — a failed posting rolls back the receipt.
                $this->posting->postPurchaseReceipt($receipt->fresh(), $actor);

                AuditService::log('purchase.received', $purchase->tenant_id, $actor, Purchase::class, $purchase->id, null, [
                    'reference' => $purchase->reference, 'receipt_no' => $receipt->receipt_no, 'lines' => count($prepared),
                ]);

                return $receipt->fresh();
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! empty($payload['idempotency_key'])) {
                $existing = PurchaseReceipt::where('tenant_id', $purchase->tenant_id)
                    ->where('idempotency_key', $payload['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // Returns to supplier — posts to the stock ledger
    // ------------------------------------------------------------------

    /**
     * Lines: purchase_item_id, quantity, batch_id?, batch_number?, serials?[].
     * Without an explicit batch, FEFO allocates the return across batches.
     */
    public function returnPurchase(Purchase $purchase, User $actor, array $payload): PurchaseReturn
    {
        $this->requirePurchasesModule($purchase->tenant);
        // Idempotency before the status gate, same reason as receipts.
        if (! empty($payload['idempotency_key'])) {
            $existing = PurchaseReturn::where('tenant_id', $purchase->tenant_id)
                ->where('idempotency_key', $payload['idempotency_key'])->first();
            if ($existing) {
                return $existing;
            }
        }
        if (! in_array($purchase->status, [Purchase::PARTIALLY_RECEIVED, Purchase::RECEIVED], true)) {
            throw ValidationException::withMessages(['purchase' => 'Only purchase orders with received goods can be returned.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $purchase->branch_id);
        BranchAccess::assertCanAccessWarehouse($actor, $purchase->warehouse_id);

        return DB::transaction(function () use ($purchase, $actor, $payload) {
            if (! empty($payload['idempotency_key'])) {
                $existing = PurchaseReturn::where('tenant_id', $purchase->tenant_id)
                    ->where('idempotency_key', $payload['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            $lines = $payload['lines'] ?? [];
            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => 'At least one return line is required.']);
            }

            $prepared = [];
            $totalValue = 0.0;
            foreach ($lines as $line) {
                $item = PurchaseItem::where('tenant_id', $purchase->tenant_id)
                    ->where('purchase_id', $purchase->id)->findOrFail((int) $line['purchase_item_id']);
                $quantity = (float) ($line['quantity'] ?? 0);
                if ($quantity <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'Return quantity must be greater than zero.']);
                }
                if ($quantity > $item->returnableQuantity() + 0.0001) {
                    throw ValidationException::withMessages(['quantity' => "Cannot return more than the received (not yet returned) quantity for {$item->product->name}."]);
                }
                $totalValue += round($quantity * (float) $item->unit_cost, 2);
                $prepared[] = ['item' => $item, 'quantity' => $quantity, 'line' => $line];
            }

            $return = PurchaseReturn::create([
                'tenant_id' => $purchase->tenant_id, 'purchase_id' => $purchase->id,
                'branch_id' => $purchase->branch_id, 'warehouse_id' => $purchase->warehouse_id,
                'return_no' => $this->nextReference($purchase->tenant, null, PurchaseReturn::class, 'PRTN'),
                'reason' => $payload['reason'] ?? null, 'total_value' => $totalValue,
                'returned_by' => $actor->id, 'idempotency_key' => $payload['idempotency_key'] ?? null,
            ]);

            $stockLines = [];
            foreach ($prepared as $row) {
                $stockLines[] = [
                    'product_id' => $row['item']->product_id, 'variant_id' => $row['item']->variant_id,
                    'batch_id' => $row['line']['batch_id'] ?? 0, 'batch_number' => $row['line']['batch_number'] ?? null,
                    'quantity' => $row['quantity'], 'serials' => $row['line']['serials'] ?? [],
                    'reason' => 'Returned to supplier: '.$purchase->reference,
                ];
            }

            $movements = $this->inventory->stockOut($purchase->tenant, $actor, [
                'branch_id' => $purchase->branch_id, 'warehouse_id' => $purchase->warehouse_id,
                'movement_type' => StockMovement::RETURN_OUT,
                'reference_type' => PurchaseReturn::class, 'reference_id' => $return->id,
                'idempotency_key' => ! empty($payload['idempotency_key']) ? $payload['idempotency_key'].':stock' : null,
                'lines' => $stockLines,
            ]);

            // Record which batch each returned unit actually came from.
            $serialsByItem = [];
            foreach ($prepared as $row) {
                $serialsByItem[$row['item']->id] = $row['line']['serials'] ?? null;
            }
            $itemByProductVariant = [];
            foreach ($prepared as $row) {
                $itemByProductVariant[$row['item']->product_id.':'.$row['item']->variant_id] = $row['item'];
            }
            $serialsUsed = [];
            foreach ($movements as $movement) {
                $item = $itemByProductVariant[$movement->product_id.':'.$movement->variant_id] ?? null;
                if (! $item) {
                    continue;
                }
                $serials = null;
                if (! empty($serialsByItem[$item->id]) && empty($serialsUsed[$item->id])) {
                    $serials = $serialsByItem[$item->id];
                    $serialsUsed[$item->id] = true;
                }
                PurchaseReturnItem::create([
                    'tenant_id' => $purchase->tenant_id, 'purchase_return_id' => $return->id,
                    'purchase_item_id' => $item->id, 'product_id' => $movement->product_id,
                    'variant_id' => $movement->variant_id, 'batch_id' => $movement->batch_id,
                    'quantity' => $movement->quantity, 'unit_cost' => $item->unit_cost,
                    'serial_numbers' => $serials,
                ]);
            }

            foreach ($prepared as $row) {
                $row['item']->increment('returned_quantity', $row['quantity']);
            }
            $this->recalcTotals($purchase);

            // Accounting: Dr Accounts Payable / Cr Inventory at original cost.
            $this->posting->postPurchaseReturn($return->fresh(), $actor);

            AuditService::log('purchase.returned', $purchase->tenant_id, $actor, Purchase::class, $purchase->id, null, [
                'reference' => $purchase->reference, 'return_no' => $return->return_no, 'total_value' => $totalValue,
            ]);

            return $return->fresh();
        });
    }

    // ------------------------------------------------------------------
    // Payments
    // ------------------------------------------------------------------

    /** @throws ValidationException|AuthorizationException */
    public function recordPayment(Purchase $purchase, User $actor, array $data): PurchasePayment
    {
        $this->requirePurchasesModule($purchase->tenant);
        // Idempotency before the status gates: a retried payment returns
        // the original record even if the order's status has since changed.
        if (! empty($data['idempotency_key'])) {
            $existing = PurchasePayment::where('tenant_id', $purchase->tenant_id)
                ->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                return $existing;
            }
        }
        if ($purchase->status === Purchase::CANCELLED) {
            throw ValidationException::withMessages(['purchase' => 'A cancelled purchase order cannot receive payments.']);
        }
        if ($purchase->status === Purchase::DRAFT) {
            throw ValidationException::withMessages(['purchase' => 'Place the purchase order before recording a payment.']);
        }
        if (! empty($data['branch_id'])) {
            BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        }

        // Three attempts: Laravel retries deadlock victims, and the
        // in-transaction replay check below resolves the race on retry.
        // A concurrent insert can still surface as a unique violation;
        // the catch turns it into a replay of the winning payment.
        try {
            return DB::transaction(function () use ($purchase, $actor, $data) {
            if (! empty($data['idempotency_key'])) {
                $existing = PurchasePayment::where('tenant_id', $purchase->tenant_id)
                    ->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            $amount = (float) ($data['amount'] ?? 0);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Payment amount must be greater than zero.']);
            }
            $due = $purchase->dueAmount();
            if ($amount > $due + 0.005) {
                throw ValidationException::withMessages(['amount' => 'Payment exceeds the amount due ('.number_format($due, 2).').']);
            }
            $method = $data['payment_method'] ?? 'cash';
            if (! in_array($method, PurchasePayment::METHODS, true)) {
                throw ValidationException::withMessages(['payment_method' => 'Unknown payment method.']);
            }
            if ($method === 'advance') {
                $this->posting->assertAdvanceSufficient($purchase->tenant, 'supplier', $purchase->supplier_id, $amount);
            }

            $payment = PurchasePayment::create([
                'tenant_id' => $purchase->tenant_id, 'purchase_id' => $purchase->id,
                'supplier_id' => $purchase->supplier_id, 'branch_id' => $data['branch_id'] ?? $purchase->branch_id,
                'amount' => $amount, 'payment_method' => $method,
                'reference' => $data['reference'] ?? null, 'paid_at' => $data['paid_at'] ?? now()->toDateString(),
                'notes' => $data['notes'] ?? null, 'recorded_by' => $actor->id,
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
            $this->recalcTotals($purchase);

            // Accounting: Dr Accounts Payable / Cr Cash-Bank (or Cr
            // Supplier Advances when applying a recorded advance).
            $this->posting->postPurchasePayment($payment->fresh(), $actor);

            AuditService::log('purchase.payment', $purchase->tenant_id, $actor, Purchase::class, $purchase->id, null, [
                'reference' => $purchase->reference, 'amount' => $amount, 'method' => $method,
            ]);

            return $payment;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! empty($data['idempotency_key'])) {
                $existing = PurchasePayment::where('tenant_id', $purchase->tenant_id)
                    ->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // Queries (branch-scoped for staff)
    // ------------------------------------------------------------------

    public function purchasesQuery(Tenant $tenant, User $actor, array $filters = []): Builder
    {
        $query = Purchase::where('tenant_id', $tenant->id)->with(['supplier', 'branch']);
        $accessible = $actor->accessibleBranchIds();
        if (! $actor->isTenantOwner() && ! $actor->isTenantAdmin()) {
            $query->whereIn('branch_id', $accessible);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search): void {
                $q->where('reference', 'like', '%'.$search.'%')
                    ->orWhereHas('supplier', fn (Builder $s) => $s->where('name', 'like', '%'.$search.'%'));
            });
        }

        return $query->orderByDesc('order_date')->orderByDesc('id');
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Validate PO lines. One line per product+variant; inactive products
     * cannot be ordered; quantities and costs must be sane.
     */
    private function validatedLines(Tenant $tenant, array $lines): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'At least one purchase line is required.']);
        }
        $seen = [];
        $validated = [];
        foreach ($lines as $line) {
            $product = $this->inventory->resolveProduct($tenant, (int) ($line['product_id'] ?? 0));
            if ($product->status === 'inactive') {
                throw ValidationException::withMessages(['product' => "{$product->name} is inactive and cannot be ordered."]);
            }
            $variantId = (int) ($line['variant_id'] ?? 0);
            $this->inventory->resolveVariant($tenant, $product, $variantId);
            $key = $product->id.':'.$variantId;
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['lines' => 'Each product/variant may appear only once per purchase order. Combine the quantities.']);
            }
            $seen[$key] = true;

            $quantity = (float) ($line['quantity'] ?? 0);
            $unitCost = (float) ($line['unit_cost'] ?? 0);
            $discount = (float) ($line['discount_amount'] ?? 0);
            $taxPercent = (float) ($line['tax_percent'] ?? 0);
            if ($quantity <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Quantity must be greater than zero.']);
            }
            if ($unitCost < 0) {
                throw ValidationException::withMessages(['unit_cost' => 'Unit cost cannot be negative.']);
            }
            if ($discount < 0 || $discount > $quantity * $unitCost + 0.005) {
                throw ValidationException::withMessages(['discount_amount' => 'Discount cannot exceed the line gross amount.']);
            }
            if ($taxPercent < 0 || $taxPercent > 100) {
                throw ValidationException::withMessages(['tax_percent' => 'Tax percent must be between 0 and 100.']);
            }
            $net = $quantity * $unitCost - $discount;
            $tax = round($net * $taxPercent / 100, 2);
            $validated[] = [
                'product_id' => $product->id, 'variant_id' => $variantId,
                'quantity' => $quantity, 'unit_cost' => $unitCost,
                'discount_amount' => $discount, 'tax_percent' => $taxPercent,
                'line_total' => round($net + $tax, 2),
            ];
        }

        return $validated;
    }

    private function totals(array $lines): array
    {
        $subtotal = 0.0;
        $discount = 0.0;
        $tax = 0.0;
        foreach ($lines as $line) {
            $subtotal += $line['quantity'] * $line['unit_cost'];
            $discount += $line['discount_amount'];
            $tax += round(($line['quantity'] * $line['unit_cost'] - $line['discount_amount']) * $line['tax_percent'] / 100, 2);
        }

        return [
            'subtotal' => round($subtotal, 2), 'discount_total' => round($discount, 2),
            'tax_total' => round($tax, 2), 'grand_total' => round($subtotal - $discount + $tax, 2),
        ];
    }

    private function refreshStatus(Purchase $purchase): void
    {
        $purchase->load('items');
        $ordered = $purchase->items->sum(fn ($i) => (float) $i->quantity);
        $received = $purchase->items->sum(fn ($i) => (float) $i->received_quantity);
        $purchase->update(['status' => $received + 0.0001 >= $ordered ? Purchase::RECEIVED : Purchase::PARTIALLY_RECEIVED]);
    }

    private function recalcTotals(Purchase $purchase): void
    {
        $purchase->update([
            'paid_amount' => PurchasePayment::where('purchase_id', $purchase->id)->sum('amount'),
            'returned_total' => PurchaseReturn::where('purchase_id', $purchase->id)->sum('total_value'),
        ]);
    }

    /**
     * Sequential document reference, unique per tenant. A caller-supplied
     * reference is validated for uniqueness instead. The unique DB
     * constraint is the final guard against a race.
     */
    private function nextReference(Tenant $tenant, ?string $supplied, string $model, string $prefix, ?int $excludeId = null): string
    {
        if ($supplied !== null && trim($supplied) !== '') {
            $reference = trim($supplied);
            $hit = $model::where('tenant_id', $tenant->id)->where('reference', $reference)
                ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))->exists();
            if ($hit) {
                throw ValidationException::withMessages(['reference' => 'This reference is already used in your business.']);
            }

            return $reference;
        }

        $maxId = $model::where('tenant_id', $tenant->id)->lockForUpdate()->max('id') ?? 0;

        return $prefix.'-'.str_pad((string) ($maxId + 1), 6, '0', STR_PAD_LEFT);
    }
}
