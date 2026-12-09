<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Customer;
use App\Models\CustomerProductPrice;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\RegisterMovement;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\SerialNumber;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sales and POS checkout.
 *
 * Prices, discounts, taxes and totals are always computed server-side;
 * the client sends products, quantities, units and discount intent only.
 * Stock is deducted exclusively through InventoryService inside the
 * same transaction as the invoice, so an invoice and its movements can
 * never disagree. Completed invoices are never edited or deleted —
 * cancellations post reversal movements and returns post new movements.
 * Payment methods here are manually recorded; no payment gateway is
 * claimed or integrated.
 */
final class SaleService
{
    public function __construct(
        private EntitlementService $entitlements,
        private InventoryService $inventory,
        private AccountingPostingService $posting,
        private PharmacyService $pharmacy,
    ) {}

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    public function allowsNegativeStock(Tenant $tenant): bool
    {
        return TenantSetting::where('tenant_id', $tenant->id)
            ->where('key', 'pos.allow_negative_stock')->value('value') === '1';
    }

    public function prescriptionRecordingRequired(Tenant $tenant): bool
    {
        return TenantSetting::where('tenant_id', $tenant->id)
            ->where('key', 'pos.require_prescription_record')->value('value') === '1';
    }

    public function setSetting(Tenant $tenant, User $actor, string $key, string $value): void
    {
        $allowed = ['pos.allow_negative_stock', 'pos.require_prescription_record', 'pos.receipt_header', 'pos.receipt_footer'];
        if (! in_array($key, $allowed, true)) {
            throw ValidationException::withMessages(['setting' => 'Unknown POS setting.']);
        }
        $setting = TenantSetting::where('tenant_id', $tenant->id)->where('key', $key)->first();
        $before = $setting ? ['key' => $key, 'value' => $setting->value] : null;
        TenantSetting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'key' => $key],
            ['value' => $value],
        );
        AuditService::log('pos.setting_changed', $tenant->id, $actor, TenantSetting::class, $setting?->id, $before, ['key' => $key, 'value' => $value]);
    }

    public function receiptSettings(Tenant $tenant): array
    {
        $values = TenantSetting::where('tenant_id', $tenant->id)
            ->whereIn('key', ['pos.receipt_header', 'pos.receipt_footer'])
            ->pluck('value', 'key')->all();

        return [
            'header' => $values['pos.receipt_header'] ?? $tenant->business_name ?? 'Bikrify ERP',
            'footer' => $values['pos.receipt_footer'] ?? 'Thank you for shopping with us.',
        ];
    }

    // ------------------------------------------------------------------
    // Resolution
    // ------------------------------------------------------------------

    public function resolveSale(Tenant $tenant, int $saleId): Sale
    {
        return Sale::where('tenant_id', $tenant->id)->findOrFail($saleId);
    }

    private function requirePosModule(Tenant $tenant): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'pos')) {
            throw new AuthorizationException('The POS module is not enabled for this subscription.');
        }
    }

    private function requireSalesModule(Tenant $tenant): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'sales')) {
            throw new AuthorizationException('The sales module is not enabled for this subscription.');
        }
    }

    private function requireFeature(Tenant $tenant, string $feature): void
    {
        if (! $this->entitlements->featureEnabled($tenant, $feature)) {
            throw ValidationException::withMessages(['feature' => 'This feature is not included in your package. Please upgrade.']);
        }
    }

    // ------------------------------------------------------------------
    // Pricing (server-side only)
    // ------------------------------------------------------------------

    /** Price per base unit: customer price, then quantity tier, then variant/product price. */
    public function resolvePrice(Tenant $tenant, ?Customer $customer, Product $product, int $variantId, float $baseQuantity): float
    {
        if ($customer) {
            $special = CustomerProductPrice::where('tenant_id', $tenant->id)
                ->where('customer_id', $customer->id)->where('product_id', $product->id)
                ->whereIn('variant_id', [$variantId, 0])->orderByDesc('variant_id')->first();
            if ($special) {
                return (float) $special->price;
            }
        }

        $tier = ProductPriceTier::where('tenant_id', $tenant->id)->where('product_id', $product->id)
            ->whereIn('variant_id', [$variantId, 0])->where('min_quantity', '<=', $baseQuantity)
            ->orderByDesc('min_quantity')->orderByDesc('variant_id')->first();
        if ($tier) {
            return (float) $tier->price;
        }

        if ($variantId > 0) {
            $variant = $product->variants()->find($variantId);
            if ($variant) {
                return (float) $variant->selling_price;
            }
        }

        return (float) $product->selling_price;
    }

    /**
     * Validate and price raw cart lines. Input per line: product_id,
     * variant_id?, unit_id?, quantity, discount_amount?, tax_percent?,
     * batch_id?, batch_number?, serials?[], prescription_ref?.
     * Returns resolved lines with base quantities and totals.
     */
    public function calculateLines(Tenant $tenant, ?Customer $customer, array $lines): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'At least one sale line is required.']);
        }
        $anyDiscount = false;
        $resolved = [];
        foreach ($lines as $line) {
            $product = $this->inventory->resolveProduct($tenant, (int) ($line['product_id'] ?? 0));
            if ($product->status === 'inactive') {
                throw ValidationException::withMessages(['product' => "{$product->name} is inactive and cannot be sold."]);
            }
            $variantId = (int) ($line['variant_id'] ?? 0);
            $this->inventory->resolveVariant($tenant, $product, $variantId);

            // Unit conversion: the chosen unit must be the product's own
            // unit (factor 1) or a unit derived from it.
            $unitFactor = 1.0;
            $unitName = $product->unitName();
            if (! empty($line['unit_id'])) {
                $unit = Unit::where('tenant_id', $tenant->id)->findOrFail((int) $line['unit_id']);
                if ((int) $unit->id === (int) $product->unit_id) {
                    $unitFactor = 1.0;
                } elseif ((int) $unit->base_unit_id === (int) $product->unit_id) {
                    $unitFactor = (float) $unit->conversion_factor;
                } else {
                    throw ValidationException::withMessages(['unit' => "Unit {$unit->name} cannot be used for {$product->name}."]);
                }
                $unitName = $unit->name;
            }
            if ($unitFactor <= 0) {
                throw ValidationException::withMessages(['unit' => 'Invalid unit conversion factor.']);
            }

            $quantity = (float) ($line['quantity'] ?? 0);
            if ($quantity <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Quantity must be greater than zero.']);
            }
            $baseQuantity = round($quantity * $unitFactor, 4);
            $unitPrice = $this->resolvePrice($tenant, $customer, $product, $variantId, $baseQuantity);
            $discount = (float) ($line['discount_amount'] ?? 0);
            $gross = $baseQuantity * $unitPrice;
            if ($discount < 0 || $discount > $gross + 0.005) {
                throw ValidationException::withMessages(['discount_amount' => 'Line discount cannot exceed the line gross amount.']);
            }
            if ($discount > 0) {
                $anyDiscount = true;
            }
            $taxPercent = (float) ($line['tax_percent'] ?? $product->tax_percent ?? 0);
            if ($taxPercent < 0 || $taxPercent > 100) {
                throw ValidationException::withMessages(['tax_percent' => 'Tax percent must be between 0 and 100.']);
            }
            $net = $gross - $discount;
            $tax = round($net * $taxPercent / 100, 2);

            $resolved[] = [
                'product' => $product, 'product_id' => $product->id, 'variant_id' => $variantId,
                'unit_name' => $unitName, 'unit_factor' => $unitFactor,
                'quantity' => $quantity, 'base_quantity' => $baseQuantity,
                'unit_price' => $unitPrice, 'unit_cost' => 0.0,
                'discount_amount' => $discount, 'tax_percent' => $taxPercent,
                'line_total' => round($net + $tax, 2),
                'batch_id' => (int) ($line['batch_id'] ?? 0),
                'batch_number' => $line['batch_number'] ?? null,
                'serials' => $line['serials'] ?? [],
                'prescription_ref' => $line['prescription_ref'] ?? null,
            ];
        }

        if ($anyDiscount) {
            $this->requireFeature($tenant, 'pos.discount');
        }

        return $resolved;
    }

    /**
     * Invoice totals. An invoice-level discount is allocated across
     * lines in proportion to their net amounts before tax, so tax is
     * charged on the discounted value.
     */
    public function computeTotals(array $resolvedLines, float $invoiceDiscount): array
    {
        $subtotal = 0.0;
        $lineDiscount = 0.0;
        $lineNet = 0.0;
        foreach ($resolvedLines as $line) {
            $subtotal += $line['base_quantity'] * $line['unit_price'];
            $lineDiscount += $line['discount_amount'];
            $lineNet += $line['base_quantity'] * $line['unit_price'] - $line['discount_amount'];
        }
        if ($invoiceDiscount < 0 || $invoiceDiscount > $lineNet + 0.005) {
            throw ValidationException::withMessages(['invoice_discount' => 'Invoice discount cannot exceed the invoice net amount.']);
        }
        $tax = 0.0;
        foreach ($resolvedLines as $line) {
            $net = $line['base_quantity'] * $line['unit_price'] - $line['discount_amount'];
            $share = $lineNet > 0 ? $invoiceDiscount * $net / $lineNet : 0;
            $tax += round(($net - $share) * $line['tax_percent'] / 100, 2);
        }

        return [
            'subtotal' => round($subtotal, 2),
            'discount_total' => round($lineDiscount + $invoiceDiscount, 2),
            'tax_total' => round($tax, 2),
            'grand_total' => round($lineNet - $invoiceDiscount + $tax, 2),
        ];
    }

    private function totals(array $resolvedLines, float $invoiceDiscount): array
    {
        return $this->computeTotals($resolvedLines, $invoiceDiscount);
    }

    // ------------------------------------------------------------------
    // Drafts and held carts
    // ------------------------------------------------------------------

    /**
     * Create a draft (back-office) or held (cashier-parked) sale. Held
     * sales reserve stock; drafts do not. Neither deducts stock.
     */
    public function createDraftSale(Tenant $tenant, User $actor, array $data, string $status = Sale::DRAFT): Sale
    {
        $this->requirePosModule($tenant);
        if (! in_array($status, [Sale::DRAFT, Sale::HELD], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid draft status.']);
        }
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['warehouse_id']);

        return DB::transaction(function () use ($tenant, $actor, $data, $status) {
            if (! empty($data['idempotency_key'])) {
                $existing = Sale::where('tenant_id', $tenant->id)->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }
            $customer = ! empty($data['customer_id'])
                ? Customer::where('tenant_id', $tenant->id)->findOrFail((int) $data['customer_id']) : null;
            $resolved = $this->calculateLines($tenant, $customer, $data['lines'] ?? []);
            $invoiceDiscount = (float) ($data['invoice_discount'] ?? 0);
            if ($invoiceDiscount > 0) {
                $this->requireFeature($tenant, 'pos.discount');
            }
            $totals = $this->totals($resolved, $invoiceDiscount);

            $sale = Sale::create([
                'tenant_id' => $tenant->id, 'branch_id' => (int) $data['branch_id'],
                'warehouse_id' => (int) $data['warehouse_id'], 'customer_id' => $customer?->id,
                'cashier_id' => $actor->id,
                'invoice_no' => $this->nextReference($tenant, $data['invoice_no'] ?? null),
                'total' => $totals['grand_total'], 'paid' => 0, 'due' => $totals['grand_total'],
                'status' => $status, 'source' => $data['source'] ?? 'pos',
                'notes' => $data['notes'] ?? null, 'idempotency_key' => $data['idempotency_key'] ?? null,
                ...$totals,
            ]);
            $this->syncItems($sale, $resolved);

            if ($status === Sale::HELD) {
                $this->reserveForSale($tenant, $actor, $sale);
            }

            AuditService::log($status === Sale::HELD ? 'sale.held' : 'sale.draft_created', $tenant->id, $actor, Sale::class, $sale->id, null, [
                'invoice_no' => $sale->invoice_no, 'grand_total' => (float) $sale->grand_total,
            ]);

            return $sale->fresh();
        });
    }

    public function updateDraftSale(Sale $sale, User $actor, array $data): Sale
    {
        $this->requirePosModule($sale->tenant);
        if (! $sale->isEditable()) {
            throw ValidationException::withMessages(['sale' => 'Only draft or held sales can be edited.']);
        }
        BranchAccess::assertCanAccessBranch($actor, (int) ($data['branch_id'] ?? $sale->branch_id));
        BranchAccess::assertCanAccessWarehouse($actor, (int) ($data['warehouse_id'] ?? $sale->warehouse_id));

        return DB::transaction(function () use ($sale, $actor, $data) {
            $this->releaseReservations($sale);
            $customer = ! empty($data['customer_id'])
                ? Customer::where('tenant_id', $sale->tenant_id)->findOrFail((int) $data['customer_id'])
                : (array_key_exists('customer_id', $data) ? null : $sale->customer);
            $resolved = $this->calculateLines($sale->tenant, $customer, $data['lines'] ?? []);
            $invoiceDiscount = (float) ($data['invoice_discount'] ?? 0);
            if ($invoiceDiscount > 0) {
                $this->requireFeature($sale->tenant, 'pos.discount');
            }
            $totals = $this->totals($resolved, $invoiceDiscount);
            $before = $sale->only(['invoice_no', 'grand_total', 'status']);

            $sale->update([
                'branch_id' => (int) ($data['branch_id'] ?? $sale->branch_id),
                'warehouse_id' => (int) ($data['warehouse_id'] ?? $sale->warehouse_id),
                'customer_id' => $customer?->id, 'notes' => $data['notes'] ?? $sale->notes,
                'total' => $totals['grand_total'], 'due' => $totals['grand_total'],
                ...$totals,
            ]);
            $sale->items()->delete();
            $this->syncItems($sale, $resolved);
            if ($sale->status === Sale::HELD) {
                $this->reserveForSale($sale->tenant, $actor, $sale);
            }

            AuditService::log('sale.draft_updated', $sale->tenant_id, $actor, Sale::class, $sale->id, $before, [
                'invoice_no' => $sale->invoice_no, 'grand_total' => (float) $sale->grand_total,
            ]);

            return $sale->fresh();
        });
    }

    public function cancelDraftSale(Sale $sale, User $actor): Sale
    {
        if (! $sale->isEditable()) {
            throw ValidationException::withMessages(['sale' => 'Only draft or held sales can be discarded.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $sale->branch_id);

        return DB::transaction(function () use ($sale, $actor) {
            $this->releaseReservations($sale);
            $sale->update(['status' => Sale::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => 'Draft discarded before completion.']);
            AuditService::log('sale.draft_cancelled', $sale->tenant_id, $actor, Sale::class, $sale->id, null, ['invoice_no' => $sale->invoice_no]);

            return $sale->fresh();
        });
    }

    private function syncItems(Sale $sale, array $resolved): void
    {
        foreach ($resolved as $line) {
            SaleItem::create([
                'tenant_id' => $sale->tenant_id, 'sale_id' => $sale->id,
                'product_id' => $line['product_id'], 'variant_id' => $line['variant_id'],
                'unit_name' => $line['unit_name'], 'unit_factor' => $line['unit_factor'],
                'quantity' => $line['quantity'], 'base_quantity' => $line['base_quantity'],
                'unit_price' => $line['unit_price'], 'unit_cost' => 0,
                'discount_amount' => $line['discount_amount'], 'tax_percent' => $line['tax_percent'],
                'line_total' => $line['line_total'],
                'serial_numbers' => $line['serials'] ?: null,
                'prescription_ref' => $line['prescription_ref'],
            ]);
        }
    }

    // ------------------------------------------------------------------
    // Checkout — the transactional core
    // ------------------------------------------------------------------

    /** One-call POS checkout: draft + complete in a single transaction. Replaying with the same idempotency key returns the completed sale instead of deducting twice. $settlement carries an exchange credit issued by exchangeSale — never client input. */
    public function checkout(Tenant $tenant, User $actor, array $data, array $settlement = []): Sale
    {
        return DB::transaction(function () use ($tenant, $actor, $data, $settlement) {
            $sale = $this->createDraftSale($tenant, $actor, $data, Sale::DRAFT);
            if ($sale->status === Sale::COMPLETED) {
                return $sale;
            }

            return $this->completeSale($sale, $actor, $data, $settlement);
        });
    }

    /**
     * Complete a draft/held sale: release its reservations, deduct stock
     * through the ledger, record payments, link the cash register.
     * Re-running completion on a completed sale is rejected — stock is
     * deducted exactly once.
     */
    public function completeSale(Sale $sale, User $actor, array $data, array $settlement = []): Sale
    {
        $this->requirePosModule($sale->tenant);
        if (! $sale->isEditable()) {
            throw ValidationException::withMessages(['sale' => 'This sale cannot be completed in its current status.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $sale->branch_id);
        BranchAccess::assertCanAccessWarehouse($actor, $sale->warehouse_id);

        return DB::transaction(function () use ($sale, $actor, $data, $settlement) {
            $tenant = $sale->tenant;
            $sale->load('items.product');
            $customer = $sale->customer;

            // Re-price from current master data so a stale draft cannot
            // checkout at prices the tenant has since changed. Batch,
            // serial and prescription choices supplied at completion time
            // (aligned with the draft lines by position, or keyed by
            // sale-item id) override what the draft stored.
            $lineChoices = $data['lines'] ?? [];
            $batchChoices = $data['batches'] ?? [];
            $resolved = [];
            foreach ($sale->items as $index => $item) {
                $choice = $lineChoices[$index] ?? [];
                if (! empty($choice['serials'])) {
                    $item->update(['serial_numbers' => array_values($choice['serials'])]);
                }
                if (! empty($choice['prescription_ref'])) {
                    $item->update(['prescription_ref' => $choice['prescription_ref']]);
                }
                $unitPrice = $this->resolvePrice($tenant, $customer, $item->product, (int) $item->variant_id, (float) $item->base_quantity);
                $gross = (float) $item->base_quantity * $unitPrice;
                if ((float) $item->discount_amount > $gross + 0.005) {
                    throw ValidationException::withMessages(['discount_amount' => "Prices changed since this draft was saved; the discount on {$item->product->name} now exceeds its gross amount. Review the draft."]);
                }
                $net = $gross - (float) $item->discount_amount;
                $tax = round($net * (float) $item->tax_percent / 100, 2);
                $resolved[] = ['item' => $item, 'unit_price' => $unitPrice, 'line_total' => round($net + $tax, 2),
                    'batch_id' => (int) ($batchChoices[$item->id] ?? $choice['batch_id'] ?? 0)];
            }
            $invoiceDiscount = max(0, (float) $sale->discount_total - $sale->items->sum(fn ($i) => (float) $i->discount_amount));
            $totals = $this->totals(array_map(fn ($r) => [
                'base_quantity' => (float) $r['item']->base_quantity, 'unit_price' => $r['unit_price'],
                'discount_amount' => (float) $r['item']->discount_amount, 'tax_percent' => (float) $r['item']->tax_percent,
            ], $resolved), $invoiceDiscount);
            foreach ($resolved as $row) {
                $row['item']->update(['unit_price' => $row['unit_price'], 'line_total' => $row['line_total']]);
            }
            $sale->update(['subtotal' => $totals['subtotal'], 'discount_total' => $totals['discount_total'], 'tax_total' => $totals['tax_total'], 'grand_total' => $totals['grand_total'], 'total' => $totals['grand_total']]);

            $this->assertPrescriptionRules($tenant, $sale);

            // Phase 8: when a prescription record is linked, validate it
            // authoritatively (verified, in date, remaining quantity)
            // and record the links before any stock moves.
            $this->pharmacy?->assertPrescriptionLinks($tenant, $sale, $data, $resolved);

            // Release this sale's own hold reservations before deducting,
            // otherwise the reservation would block its own checkout.
            $this->releaseReservations($sale);

            // Stock deduction — one ledger call, row-locked, idempotent.
            $stockLines = [];
            foreach ($resolved as $row) {
                $item = $row['item'];
                $line = [
                    'product_id' => $item->product_id, 'variant_id' => (int) $item->variant_id,
                    'quantity' => (float) $item->base_quantity,
                    'serials' => $item->fresh()->serial_numbers ?? [],
                    'reason' => 'Sale '.$sale->invoice_no,
                ];
                if ($row['batch_id'] > 0) {
                    $line['batch_id'] = $row['batch_id'];
                }
                $stockLines[] = $line;
            }
            $stockKey = ! empty($data['idempotency_key']) ? $data['idempotency_key'].':stock' : null;
            $movements = $this->inventory->stockOut($tenant, $actor, [
                'branch_id' => $sale->branch_id, 'warehouse_id' => $sale->warehouse_id,
                'movement_type' => StockMovement::SALE_OUT,
                'reference_type' => Sale::class, 'reference_id' => $sale->id,
                'allow_negative_stock' => $this->allowsNegativeStock($tenant),
                'idempotency_key' => $stockKey, 'lines' => $stockLines,
            ]);

            // Snapshot the inventory cost each line actually consumed,
            // for gross-profit reporting. No movement row is edited.
            $costByKey = [];
            foreach ($movements as $movement) {
                $key = $movement->product_id.':'.(int) $movement->variant_id;
                $costByKey[$key]['cost'] = ($costByKey[$key]['cost'] ?? 0) + (float) $movement->quantity * (float) $movement->unit_cost;
                $costByKey[$key]['qty'] = ($costByKey[$key]['qty'] ?? 0) + (float) $movement->quantity;
            }
            foreach ($sale->items as $item) {
                $key = $item->product_id.':'.(int) $item->variant_id;
                if (! empty($costByKey[$key]['qty'])) {
                    $item->update(['unit_cost' => round($costByKey[$key]['cost'] / $costByKey[$key]['qty'], 4)]);
                }
            }

            // Payments (split, partial, store credit) with server-side caps.
            $payments = $data['payments'] ?? [];
            $this->applyPayments($sale->fresh(), $actor, $payments, $data['idempotency_key'] ?? null, true, $settlement);

            $sale->refresh();
            $this->recalcSale($sale);
            // A credit sale (no payment, or partial) must respect the
            // customer's credit limit — including fully unpaid sales,
            // where no payment row exists to trigger the check.
            $fresh = $sale->fresh();
            if ($fresh->customer && $fresh->dueAmount() > 0) {
                $this->assertCreditLimit($fresh, $fresh->dueAmount());
            }
            $session = $this->openSessionFor($tenant, $actor, $sale->branch_id);
            $sale->update([
                'status' => Sale::COMPLETED, 'sold_at' => now(), 'cashier_id' => $actor->id,
                'register_session_id' => $session?->id,
            ]);
            $this->recordCashMovements($sale->fresh(), $actor);

            // Accounting: revenue/VAT/AR/cash + COGS journals, in the
            // same transaction — a failed posting rolls back checkout.
            $this->posting->postSale($sale->fresh(), $actor);

            AuditService::log('sale.completed', $tenant->id, $actor, Sale::class, $sale->id, null, [
                'invoice_no' => $sale->invoice_no, 'grand_total' => (float) $sale->grand_total,
                'paid' => (float) $sale->paid, 'due' => (float) $sale->due,
                'customer_id' => $sale->customer_id,
            ]);

            return $sale->fresh();
        });
    }

    /** Prescription-restricted medicines need a recorded reference when the tenant requires it. */
    private function assertPrescriptionRules(Tenant $tenant, Sale $sale): void
    {
        if (! $this->prescriptionRecordingRequired($tenant)) {
            return;
        }
        foreach ($sale->items as $item) {
            if ($item->product && $item->product->requires_prescription && empty($item->prescription_ref)) {
                throw ValidationException::withMessages(['prescription_ref' => "{$item->product->name} requires a prescription reference (tenant setting)."]);
            }
        }
    }

    // ------------------------------------------------------------------
    // Payments
    // ------------------------------------------------------------------

    /**
     * Validate and record payments against a completed sale.
     * $isCheckout=true when called from completeSale (grand total is the
     * cap); otherwise the remaining due is the cap. $settlement carries
     * an exchange credit issued in the same transaction by exchangeSale;
     * it is server-side only and reduces what the customer must pay.
     */
    private function applyPayments(Sale $sale, User $actor, array $payments, ?string $idempotencyKey, bool $isCheckout, array $settlement = []): void
    {
        $grandTotal = (float) $sale->grand_total;
        $originalRemaining = $isCheckout ? $grandTotal : $sale->dueAmount();
        $credit = max(0, min((float) ($settlement['exchange_credit'] ?? 0), $originalRemaining));
        $remaining = $originalRemaining - $credit;

        if ($payments === []) {
            if ($sale->isWalkIn() && $remaining > 0.005) {
                throw ValidationException::withMessages(['payments' => 'Walk-in sales must be paid in full at checkout.']);
            }
            // Credit sale: nothing paid now. Partial-payment feature is
            // only needed when a payment is actually recorded.
            if ($credit > 0) {
                $this->createSettlementPayment($sale, $actor, $credit, $settlement, $idempotencyKey);
            }

            return;
        }

        $totalApplied = 0.0;
        $changeDue = 0.0;

        foreach ($payments as $i => $payment) {
            $method = $payment['payment_method'] ?? 'cash';
            if (! in_array($method, SalePayment::METHODS, true)) {
                throw ValidationException::withMessages(['payment_method' => 'Unknown payment method.']);
            }
            $amount = (float) ($payment['amount'] ?? 0);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Payment amount must be greater than zero.']);
            }
            if ($method === 'store_credit') {
                $available = $this->storeCreditBalance($sale->tenant, $sale->customer);
                if ($amount > $available + 0.005) {
                    throw ValidationException::withMessages(['amount' => 'Store credit used exceeds the customer\'s available credit ('.number_format($available, 2).').']);
                }
            }
            if ($method === 'advance') {
                if (! $sale->customer) {
                    throw ValidationException::withMessages(['payment_method' => 'Walk-in sales cannot use a recorded customer advance.']);
                }
                $this->posting->assertAdvanceSufficient($sale->tenant, 'customer', $sale->customer_id, $amount);
            }
            if ($amount > $remaining - $totalApplied + 0.005) {
                if ($method === 'cash') {
                    // Cash over-tender is change, not overpayment.
                    $changeDue += $amount - ($remaining - $totalApplied);
                    $amount = $remaining - $totalApplied;
                } elseif ($method === 'store_credit' || $method === 'advance') {
                    // Unspent credit/advance simply stays available.
                    $amount = $remaining - $totalApplied;
                } else {
                    throw ValidationException::withMessages(['amount' => 'Payment exceeds the amount due ('.number_format($remaining, 2).').']);
                }
            }
            if ($amount <= 0) {
                continue;
            }
            $totalApplied += $amount;
            SalePayment::create([
                'tenant_id' => $sale->tenant_id, 'sale_id' => $sale->id, 'kind' => SalePayment::PAYMENT,
                'amount' => round($amount, 2), 'payment_method' => $method,
                'reference' => $payment['reference'] ?? null, 'paid_at' => $payment['paid_at'] ?? now()->toDateString(),
                'recorded_by' => $actor->id,
                'idempotency_key' => $idempotencyKey ? $idempotencyKey.':pay:'.$i : null,
            ]);
        }

        if ($totalApplied > 0 && $totalApplied < $remaining - 0.005) {
            $this->requireFeature($sale->tenant, 'pos.partial_payment');
            if ($sale->isWalkIn()) {
                throw ValidationException::withMessages(['payments' => 'Walk-in sales must be paid in full at checkout.']);
            }
            $this->assertCreditLimit($sale, $remaining - $totalApplied);
        }
        if ($credit > 0) {
            $this->createSettlementPayment($sale, $actor, $credit, $settlement, $idempotencyKey);
        }
        if ($totalApplied > 0) {
            $sale->update(['change_due' => round($changeDue, 2)]);
        }
    }

    /** Record an exchange settlement as a distinct, auditable payment method. */
    private function createSettlementPayment(Sale $sale, User $actor, float $credit, array $settlement, ?string $idempotencyKey): void
    {
        SalePayment::create([
            'tenant_id' => $sale->tenant_id, 'sale_id' => $sale->id, 'kind' => SalePayment::PAYMENT,
            'amount' => round($credit, 2), 'payment_method' => 'exchange_credit',
            'reference' => $settlement['reference'] ?? null, 'paid_at' => now()->toDateString(),
            'recorded_by' => $actor->id,
            'idempotency_key' => $idempotencyKey ? $idempotencyKey.':exchange' : null,
        ]);
    }

    /** Record an additional payment against a completed sale (dues collection). */
    public function recordPayment(Sale $sale, User $actor, array $data): SalePayment
    {
        $this->requireSalesModule($sale->tenant);
        if (! $sale->isCompleted()) {
            throw ValidationException::withMessages(['sale' => 'Payments can only be recorded against completed sales.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $sale->branch_id);
        $paymentKey = ! empty($data['idempotency_key']) ? $data['idempotency_key'].':pay:0' : null;
        // Idempotency before the status gates, using the exact key
        // applyPayments stores (key suffixed with :pay:0). Checking the
        // bare key could never match and duplicate payments slipped
        // through to the unique index under concurrency.
        if ($paymentKey !== null) {
            $existing = SalePayment::where('tenant_id', $sale->tenant_id)->where('idempotency_key', $paymentKey)->first();
            if ($existing) {
                return $existing;
            }
        }

        try {
            return DB::transaction(function () use ($sale, $actor, $data, $paymentKey) {
                $sale = Sale::where('tenant_id', $sale->tenant_id)->lockForUpdate()->findOrFail($sale->id);
                if ($paymentKey !== null) {
                    $existing = SalePayment::where('tenant_id', $sale->tenant_id)
                        ->where('idempotency_key', $paymentKey)->first();
                    if ($existing) {
                        return $existing;
                    }
                }
                $this->applyPayments($sale->fresh(), $actor, [[
                    'payment_method' => $data['payment_method'] ?? 'cash',
                    'amount' => $data['amount'] ?? 0,
                    'reference' => $data['reference'] ?? null,
                    'paid_at' => $data['paid_at'] ?? now()->toDateString(),
                ]], $data['idempotency_key'] ?? null, false);

                $this->recalcSale($sale->fresh());
                $this->recordCashMovements($sale->fresh(), $actor);

                $payment = SalePayment::where('tenant_id', $sale->tenant_id)->where('sale_id', $sale->id)
                    ->orderByDesc('id')->first();
                // Accounting: Dr Cash/Bank (or Advances) / Cr Accounts Receivable.
                if ($payment) {
                    $this->posting->postCustomerPayment($payment, $actor);
                }

                AuditService::log('sale.payment', $sale->tenant_id, $actor, Sale::class, $sale->id, null, [
                    'invoice_no' => $sale->invoice_no, 'amount' => (float) ($data['amount'] ?? 0),
                    'method' => $data['payment_method'] ?? 'cash',
                ]);

                return $payment;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if ($paymentKey !== null) {
                $existing = SalePayment::where('tenant_id', $sale->tenant_id)->where('idempotency_key', $paymentKey)->first();
                if ($existing) {
                    return $existing;
                }
            }

            throw $e;
        }
    }

    private function assertCreditLimit(Sale $sale, float $newDue): void
    {
        $customer = $sale->customer;
        if (! $customer || (float) $customer->credit_limit <= 0) {
            return;
        }
        $existingDues = Sale::where('tenant_id', $sale->tenant_id)->where('customer_id', $customer->id)
            ->where('id', '!=', $sale->id)->whereIn('status', [Sale::COMPLETED, Sale::RETURNED])
            ->get()->sum(fn (Sale $s) => $s->dueAmount());
        $total = $existingDues + (float) $customer->opening_balance + $newDue;
        if ($total > (float) $customer->credit_limit + 0.005) {
            throw ValidationException::withMessages(['customer' => "This sale would exceed {$customer->name}'s credit limit (".number_format((float) $customer->credit_limit, 2).').']);
        }
    }

    /** Available store credit: credit issued by returns less credit spent. */
    public function storeCreditBalance(Tenant $tenant, ?Customer $customer): float
    {
        if (! $customer) {
            return 0.0;
        }
        $issued = SaleReturn::where('tenant_id', $tenant->id)->whereHas('sale', fn ($q) => $q->where('customer_id', $customer->id))->sum('store_credit_amount');
        $spent = SalePayment::where('tenant_id', $tenant->id)->where('payment_method', 'store_credit')
            ->whereHas('sale', fn ($q) => $q->where('customer_id', $customer->id))->sum('amount');

        return max(0, (float) $issued - (float) $spent);
    }

    // ------------------------------------------------------------------
    // Cancellation (reversal records only)
    // ------------------------------------------------------------------

    public function cancelSale(Sale $sale, User $actor, ?string $reason = null): Sale
    {
        $this->requireSalesModule($sale->tenant);
        if (! $sale->isCompleted()) {
            throw ValidationException::withMessages(['sale' => 'Only completed sales can be cancelled.']);
        }
        if ($sale->returns()->exists()) {
            throw ValidationException::withMessages(['sale' => 'This sale has returns. Cancel the returns first or use the returns flow.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $sale->branch_id);
        BranchAccess::assertCanAccessWarehouse($actor, $sale->warehouse_id);

        return DB::transaction(function () use ($sale, $actor, $reason) {
            $tenant = $sale->tenant;
            $this->releaseReservations($sale);

            // Reverse exactly what checkout deducted, batch by batch, at
            // the original costs. Expired batches may return to stock
            // unsellable; serials return via their recorded numbers.
            $movements = StockMovement::where('tenant_id', $tenant->id)
                ->where('reference_type', Sale::class)->where('reference_id', $sale->id)
                ->where('movement_type', StockMovement::SALE_OUT)->orderBy('id')->get();
            // Serials are split across the movement lines in sale order,
            // so each restock line carries exactly the serials it returns.
            $serialQueues = [];
            foreach ($sale->items as $saleItem) {
                $serialQueues[$saleItem->product_id.':'.(int) $saleItem->variant_id] = array_values($saleItem->serial_numbers ?? []);
            }
            $lines = [];
            foreach ($movements as $movement) {
                $item = $sale->items()->where('product_id', $movement->product_id)
                    ->where('variant_id', (int) $movement->variant_id)->first();
                $queueKey = $movement->product_id.':'.(int) $movement->variant_id;
                $take = (int) $movement->quantity;
                $serials = array_splice($serialQueues[$queueKey], 0, $take);
                $lines[] = [
                    'product_id' => $movement->product_id, 'variant_id' => (int) $movement->variant_id,
                    'batch_id' => (int) $movement->batch_id, 'quantity' => (float) $movement->quantity,
                    'unit_cost' => (float) $movement->unit_cost,
                    'serials' => $serials,
                    'reason' => 'Sale cancelled: '.$sale->invoice_no,
                ];
            }
            if ($lines !== []) {
                $this->inventory->stockIn($tenant, $actor, [
                    'branch_id' => $sale->branch_id, 'warehouse_id' => $sale->warehouse_id,
                    'movement_type' => StockMovement::RETURN_IN,
                    'reference_type' => Sale::class, 'reference_id' => $sale->id,
                    'allow_expired_inbound' => true, 'reuse_serials' => true,
                    'idempotency_key' => 'sale-cancel:'.$sale->id,
                    'lines' => $lines,
                ]);
            }

            $sale->update([
                'status' => Sale::CANCELLED, 'cancelled_at' => now(),
                'cancelled_by' => $actor->id, 'cancel_reason' => $reason, 'due' => 0,
            ]);

            // Accounting: reverse revenue/VAT (paid portion becomes a
            // customer advance) and reverse COGS, in this transaction.
            $this->posting->postSaleCancellation($sale->fresh(), $actor);

            AuditService::log('sale.cancelled', $tenant->id, $actor, Sale::class, $sale->id, ['status' => Sale::COMPLETED], [
                'invoice_no' => $sale->invoice_no, 'reason' => $reason, 'grand_total' => (float) $sale->grand_total,
            ]);

            return $sale->fresh();
        });
    }

    // ------------------------------------------------------------------
    // Returns and exchanges
    // ------------------------------------------------------------------

    /**
     * Lines: sale_item_id, quantity (in the item's sale unit), restock?,
     * batch_id?, serials?[], inspection_notes?.
     * refund_method: none | cash | card | bank | bkash | nagad | other |
     * store_credit. The unpaid portion of a return reduces dues; only
     * the already-paid portion can come back as cash or store credit.
     * 'exchange_settlement' is an internal sentinel usable only from
     * exchangeSale ($fromExchange): the value is settled against the
     * replacement sale instead of refunded.
     */
    public function returnSale(Sale $sale, User $actor, array $data, bool $fromExchange = false): SaleReturn
    {
        $this->requireSalesModule($sale->tenant);
        $this->requireFeature($sale->tenant, 'pos.returns');
        if (! $sale->isCompleted()) {
            throw ValidationException::withMessages(['sale' => 'Only completed sales can be returned.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $sale->branch_id);
        BranchAccess::assertCanAccessWarehouse($actor, $sale->warehouse_id);

        return DB::transaction(function () use ($sale, $actor, $data, $fromExchange) {
            if (! empty($data['idempotency_key'])) {
                $existing = SaleReturn::where('tenant_id', $sale->tenant_id)
                    ->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            $lines = $data['lines'] ?? [];
            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => 'At least one return line is required.']);
            }

            $prepared = [];
            $totalValue = 0.0;
            foreach ($lines as $line) {
                $item = SaleItem::where('tenant_id', $sale->tenant_id)->where('sale_id', $sale->id)
                    ->findOrFail((int) $line['sale_item_id']);
                $quantity = (float) ($line['quantity'] ?? 0);
                if ($quantity <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'Return quantity must be greater than zero.']);
                }
                $baseQuantity = round($quantity * (float) $item->unit_factor, 4);
                if ($baseQuantity > $item->returnableQuantity() + 0.0001) {
                    throw ValidationException::withMessages(['quantity' => "Cannot return more than the unreturned quantity for {$item->product->name}."]);
                }
                $gross = $baseQuantity * (float) $item->unit_price;
                $discountShare = (float) $item->discount_amount * ($baseQuantity / (float) $item->base_quantity);
                $net = $gross - $discountShare;
                $value = round($net * (1 + (float) $item->tax_percent / 100), 2);
                $totalValue += $value;

                $serials = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $line['serials'] ?? [])));
                if ($item->product->track_serial) {
                    $soldSerials = $item->serial_numbers ?? [];
                    $unknown = array_diff($serials, $soldSerials);
                    if ($unknown !== [] || count($serials) !== (int) $baseQuantity) {
                        throw ValidationException::withMessages(['serials' => 'Returned serials must match the serials sold on this invoice, one per unit.']);
                    }
                }
                $prepared[] = [
                    'item' => $item, 'quantity' => $quantity, 'base_quantity' => $baseQuantity,
                    'value' => $value, 'restock' => (bool) ($line['restock'] ?? true),
                    'batch_id' => (int) ($line['batch_id'] ?? 0), 'serials' => $serials,
                    'inspection_notes' => $line['inspection_notes'] ?? null,
                ];
            }

            // Money: the return first reduces dues; only the paid part
            // can be refunded or turned into store credit.
            $dueBefore = $sale->dueAmount();
            $dueReduction = min($totalValue, $dueBefore);
            $remainder = round($totalValue - $dueReduction, 2);
            $refundMethod = $data['refund_method'] ?? 'none';
            $refundAmount = 0.0;
            $storeCreditAmount = 0.0;
            if ($refundMethod === 'exchange_settlement') {
                if (! $fromExchange) {
                    throw ValidationException::withMessages(['refund_method' => 'Unknown refund method.']);
                }
                // Settled against the replacement sale by exchangeSale.
            } elseif ($remainder > 0.005) {
                if ($refundMethod === 'store_credit') {
                    $storeCreditAmount = $remainder;
                } elseif (in_array($refundMethod, ['cash', 'card', 'bank', 'bkash', 'nagad', 'other'], true)) {
                    $refundAmount = $remainder;
                } elseif ($refundMethod === 'none') {
                    throw ValidationException::withMessages(['refund_method' => 'Part of this return was already paid. Choose a refund method or store credit for '.number_format($remainder, 2).'.']);
                } else {
                    throw ValidationException::withMessages(['refund_method' => 'Unknown refund method.']);
                }
            } elseif ($refundMethod !== 'none' && $refundMethod !== 'store_credit') {
                throw ValidationException::withMessages(['refund_method' => 'Nothing was paid for this portion; the return only reduces the amount due.']);
            }

            $return = SaleReturn::create([
                'tenant_id' => $sale->tenant_id, 'sale_id' => $sale->id,
                'branch_id' => $sale->branch_id, 'warehouse_id' => $sale->warehouse_id,
                'return_no' => $this->nextReferenceForReturn($sale->tenant),
                'reason' => $data['reason'] ?? null, 'total_value' => $totalValue,
                'refund_method' => $refundMethod, 'refund_amount' => $refundAmount,
                'store_credit_amount' => $storeCreditAmount,
                'returned_by' => $actor->id, 'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);

            // Restock through the ledger, batch by batch from the
            // original sale movements; damaged goods stay out of stock.
            // Serials are split across the restock lines in order, so
            // each line carries exactly the serials it returns.
            $restockLines = [];
            $returnItems = [];
            foreach ($prepared as $row) {
                $item = $row['item'];
                if (! $row['restock']) {
                    $returnItems[] = [
                        'item' => $item, 'batch_id' => $row['batch_id'], 'quantity' => $row['quantity'],
                        'base_quantity' => $row['base_quantity'], 'serials' => $row['serials'],
                        'restock' => false, 'inspection_notes' => $row['inspection_notes'],
                    ];
                    continue;
                }
                $allocations = $this->originalBatchAllocations($sale, $item, $row['base_quantity'], $row['batch_id']);
                $serialOffset = 0;
                foreach ($allocations as $allocation) {
                    $slice = array_slice($row['serials'], $serialOffset, (int) $allocation['quantity']);
                    $serialOffset += (int) $allocation['quantity'];
                    $restockLines[] = [
                        'product_id' => $item->product_id, 'variant_id' => (int) $item->variant_id,
                        'batch_id' => $allocation['batch_id'], 'quantity' => $allocation['quantity'],
                        'unit_cost' => $allocation['unit_cost'],
                        'serials' => $slice,
                        'reason' => 'Sale return: '.$sale->invoice_no,
                    ];
                    $returnItems[] = [
                        'item' => $item, 'batch_id' => $allocation['batch_id'], 'quantity' => $row['quantity'],
                        'base_quantity' => $allocation['quantity'], 'serials' => $slice,
                        'restock' => true, 'inspection_notes' => $row['inspection_notes'],
                    ];
                }
            }
            if ($restockLines !== []) {
                $this->inventory->stockIn($sale->tenant, $actor, [
                    'branch_id' => $sale->branch_id, 'warehouse_id' => $sale->warehouse_id,
                    'movement_type' => StockMovement::RETURN_IN,
                    'reference_type' => SaleReturn::class, 'reference_id' => $return->id,
                    'reuse_serials' => true,
                    'idempotency_key' => ! empty($data['idempotency_key']) ? $data['idempotency_key'].':stock' : null,
                    'lines' => $restockLines,
                ]);
            }
            foreach ($returnItems as $row) {
                SaleReturnItem::create([
                    'tenant_id' => $sale->tenant_id, 'sale_return_id' => $return->id,
                    'sale_item_id' => $row['item']->id, 'product_id' => $row['item']->product_id,
                    'variant_id' => (int) $row['item']->variant_id, 'batch_id' => $row['batch_id'],
                    'quantity' => $row['quantity'], 'base_quantity' => $row['base_quantity'],
                    'unit_price' => $row['item']->unit_price, 'restock' => $row['restock'],
                    'inspection_notes' => $row['inspection_notes'],
                    'serial_numbers' => $row['serials'] ?: null,
                ]);
            }
            foreach ($prepared as $row) {
                $row['item']->increment('returned_quantity', $row['base_quantity']);
            }

            if ($refundAmount > 0) {
                SalePayment::create([
                    'tenant_id' => $sale->tenant_id, 'sale_id' => $sale->id, 'kind' => SalePayment::REFUND,
                    'amount' => $refundAmount, 'payment_method' => $refundMethod,
                    'reference' => $return->return_no, 'paid_at' => now()->toDateString(),
                    'recorded_by' => $actor->id,
                    'idempotency_key' => ! empty($data['idempotency_key']) ? $data['idempotency_key'].':refund' : null,
                ]);
            }

            $this->recalcSale($sale->fresh());
            $sale->refresh();
            if ($sale->items()->whereRaw('returned_quantity + 0.0001 < base_quantity')->doesntExist()) {
                $sale->update(['status' => Sale::RETURNED]);
            }
            if ($refundAmount > 0 && $refundMethod === 'cash') {
                $this->recordCashMovement($sale->fresh(), $actor, RegisterMovement::REFUND, $refundAmount, SaleReturn::class, $return->id, 'Refund '.$return->return_no);
            }

            AuditService::log('sale.returned', $sale->tenant_id, $actor, Sale::class, $sale->id, null, [
                'invoice_no' => $sale->invoice_no, 'return_no' => $return->return_no,
                'total_value' => $totalValue, 'refund_method' => $refundMethod,
            ]);

            // Accounting: Dr Sales Return / Cr AR-or-Cash/Advances, plus
            // Dr Inventory / Cr COGS for restocked goods only.
            $this->posting->postSaleReturn($return->fresh(), $actor);

            // Phase 8: release returned quantities back to the linked
            // prescription so the patient may re-collect them.
            $this->pharmacy?->releaseReturnedDispensing($return->fresh(), $actor);

            return $return->fresh();
        });
    }

    /** Allocate a return across the batches the original sale deducted, in sale order. */
    private function originalBatchAllocations(Sale $sale, SaleItem $item, float $baseQuantity, int $preferredBatchId): array
    {
        if ($preferredBatchId > 0) {
            $batch = Batch::where('tenant_id', $sale->tenant_id)->where('product_id', $item->product_id)->findOrFail($preferredBatchId);
            if ((int) $batch->variant_id !== (int) $item->variant_id) {
                throw ValidationException::withMessages(['batch' => 'The selected batch does not belong to this variant.']);
            }

            return [['batch_id' => $preferredBatchId, 'quantity' => $baseQuantity, 'unit_cost' => (float) $item->unit_cost]];
        }

        $movements = StockMovement::where('tenant_id', $sale->tenant_id)
            ->where('reference_type', Sale::class)->where('reference_id', $sale->id)
            ->where('product_id', $item->product_id)->where('variant_id', (int) $item->variant_id)
            ->where('movement_type', StockMovement::SALE_OUT)->orderBy('id')->get();
        $allocations = [];
        $remaining = $baseQuantity;
        foreach ($movements as $movement) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (float) $movement->quantity);
            $allocations[] = ['batch_id' => (int) $movement->batch_id, 'quantity' => $take, 'unit_cost' => (float) $movement->unit_cost];
            $remaining -= $take;
        }
        if ($remaining > 0.0001) {
            // Negative-stock sales may have deducted without a batch
            // balance; restock to the unbatched balance.
            $allocations[] = ['batch_id' => 0, 'quantity' => $remaining, 'unit_cost' => (float) $item->unit_cost];
        }

        return $allocations;
    }

    /**
     * Exchange: return the old goods and sell replacements in one
     * transaction. The return's value settles against the replacement
     * sale as exchange credit; any price difference is paid normally,
     * and any excess credit over the replacement total is forfeited
     * for walk-in sales (it has no customer account to land in).
     */
    public function exchangeSale(Sale $sale, User $actor, array $returnData, array $newSaleData): array
    {
        return DB::transaction(function () use ($sale, $actor, $returnData, $newSaleData) {
            $returnData['refund_method'] = 'exchange_settlement';
            $return = $this->returnSale($sale, $actor, $returnData, true);

            $newSale = $this->checkout($sale->tenant, $actor, array_merge($newSaleData, [
                'branch_id' => $sale->branch_id, 'warehouse_id' => $sale->warehouse_id,
                'customer_id' => $sale->customer_id,
            ]), ['exchange_credit' => (float) $return->total_value, 'reference' => $return->return_no]);
            $newSale->update(['exchanged_from_id' => $sale->id]);
            $return->update(['exchange_sale_id' => $newSale->id]);

            AuditService::log('sale.exchanged', $sale->tenant_id, $actor, Sale::class, $sale->id, null, [
                'invoice_no' => $sale->invoice_no, 'return_no' => $return->return_no,
                'exchange_invoice_no' => $newSale->invoice_no,
            ]);

            return ['return' => $return, 'sale' => $newSale];
        });
    }

    // ------------------------------------------------------------------
    // Reservations
    // ------------------------------------------------------------------

    private function reserveForSale(Tenant $tenant, User $actor, Sale $sale): void
    {
        foreach ($sale->items as $item) {
            $this->inventory->reserve($tenant, $actor, [
                'branch_id' => $sale->branch_id, 'warehouse_id' => $sale->warehouse_id,
                'product_id' => $item->product_id, 'variant_id' => (int) $item->variant_id,
                'batch_id' => 0, 'quantity' => (float) $item->base_quantity,
                'reference_type' => Sale::class, 'reference_id' => $sale->id,
                'expires_at' => now()->addHours(2),
            ]);
        }
    }

    /** Release every active reservation linked to this sale. Safe to call repeatedly. */
    public function releaseReservations(Sale $sale): void
    {
        $reservations = StockReservation::where('tenant_id', $sale->tenant_id)
            ->where('reference_type', Sale::class)->where('reference_id', $sale->id)
            ->where('status', 'active')->get();
        foreach ($reservations as $reservation) {
            $this->inventory->releaseReservation($reservation, 'released');
        }
    }

    // ------------------------------------------------------------------
    // Registers
    // ------------------------------------------------------------------

    private function openSessionFor(Tenant $tenant, User $actor, int $branchId): ?RegisterSession
    {
        return RegisterSession::where('tenant_id', $tenant->id)
            ->where('branch_id', $branchId)->where('cashier_id', $actor->id)
            ->where('status', RegisterSession::OPEN)->orderByDesc('id')->first();
    }

    private function recordCashMovements(Sale $sale, User $actor): void
    {
        $session = $sale->register_session_id
            ? RegisterSession::find($sale->register_session_id)
            : $this->openSessionFor($sale->tenant, $actor, $sale->branch_id);
        if (! $session || $session->status !== RegisterSession::OPEN) {
            return;
        }
        $cashPaid = $sale->payments()->where('kind', SalePayment::PAYMENT)->where('payment_method', 'cash')->sum('amount');
        $existing = RegisterMovement::where('register_session_id', $session->id)
            ->where('reference_type', Sale::class)->where('reference_id', $sale->id)->where('type', RegisterMovement::SALE)->sum('amount');
        $delta = (float) $cashPaid - (float) $existing;
        if ($delta > 0.005) {
            RegisterMovement::create([
                'tenant_id' => $sale->tenant_id, 'register_session_id' => $session->id,
                'type' => RegisterMovement::SALE, 'amount' => round($delta, 2),
                'reference_type' => Sale::class, 'reference_id' => $sale->id,
                'notes' => 'Cash sale '.$sale->invoice_no, 'recorded_by' => $actor->id,
            ]);
        }
    }

    private function recordCashMovement(Sale $sale, User $actor, string $type, float $amount, ?string $referenceType, $referenceId, string $notes): void
    {
        $session = $sale->register_session_id ? RegisterSession::find($sale->register_session_id) : null;
        if (! $session || $session->status !== RegisterSession::OPEN) {
            return;
        }
        RegisterMovement::create([
            'tenant_id' => $sale->tenant_id, 'register_session_id' => $session->id,
            'type' => $type, 'amount' => round($amount, 2),
            'reference_type' => $referenceType, 'reference_id' => $referenceId,
            'notes' => $notes, 'recorded_by' => $actor->id,
        ]);
    }

    // ------------------------------------------------------------------
    // Queries and totals
    // ------------------------------------------------------------------

    public function salesQuery(Tenant $tenant, User $actor, array $filters = []): Builder
    {
        $query = Sale::where('tenant_id', $tenant->id)->with(['customer', 'cashier', 'branch']);
        $accessible = $actor->accessibleBranchIds();
        if (! $actor->isTenantOwner() && ! $actor->isTenantAdmin()) {
            $query->whereIn('branch_id', $accessible);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['cashier_id'])) {
            $query->where('cashier_id', (int) $filters['cashier_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('sold_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('sold_at', '<=', $filters['to']);
        }
        if (! empty($filters['search'])) {
            $query->where('invoice_no', 'like', '%'.trim((string) $filters['search']).'%');
        }

        return $query->orderByDesc('sold_at')->orderByDesc('id');
    }

    /** Recompute paid/due/returned/refunded from payments and returns. */
    public function recalcSale(Sale $sale): void
    {
        $paid = (float) SalePayment::where('sale_id', $sale->id)->where('kind', SalePayment::PAYMENT)->sum('amount')
            - (float) SalePayment::where('sale_id', $sale->id)->where('kind', SalePayment::REFUND)->sum('amount');
        $returned = (float) SaleReturn::where('sale_id', $sale->id)->sum('total_value');
        $refunded = (float) SalePayment::where('sale_id', $sale->id)->where('kind', SalePayment::REFUND)->sum('amount');
        $sale->update([
            'paid' => round($paid, 2),
            'returned_total' => round($returned, 2),
            'refunded_total' => round($refunded, 2),
            'due' => $sale->status === Sale::CANCELLED ? 0 : round(max(0, (float) $sale->grand_total - $returned - $paid), 2),
        ]);
    }

    private function nextReference(Tenant $tenant, ?string $supplied): string
    {
        if ($supplied !== null && trim($supplied) !== '') {
            $reference = trim($supplied);
            if (Sale::where('tenant_id', $tenant->id)->where('invoice_no', $reference)->exists()) {
                throw ValidationException::withMessages(['invoice_no' => 'This invoice number is already used in your business.']);
            }

            return $reference;
        }
        $maxId = Sale::where('tenant_id', $tenant->id)->lockForUpdate()->max('id') ?? 0;

        return 'INV-'.str_pad((string) ($maxId + 1), 6, '0', STR_PAD_LEFT);
    }

    private function nextReferenceForReturn(Tenant $tenant): string
    {
        $maxId = SaleReturn::where('tenant_id', $tenant->id)->lockForUpdate()->max('id') ?? 0;

        return 'RTN-'.str_pad((string) ($maxId + 1), 6, '0', STR_PAD_LEFT);
    }
}
