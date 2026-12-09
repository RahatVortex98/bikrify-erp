<?php

namespace App\Services;

use App\Models\AccountMapping;
use App\Models\Batch;
use App\Models\Bom;
use App\Models\BomLine;
use App\Models\JournalEntry;
use App\Models\MaterialIssue;
use App\Models\Product;
use App\Models\ProductionCompletion;
use App\Models\ProductionCost;
use App\Models\ProductionLog;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\QualityInspection;
use App\Models\ScrapRecord;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\BranchAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manufacturing lifecycle on the existing catalog, stock ledger,
 * purchase and accounting infrastructure. No parallel ledger is
 * created: material consumption and finished-goods receipts move
 * through InventoryService, and every cost that reaches the GL does
 * so through AccountingPostingService with the existing journal
 * engine. A production plan never reserves or consumes stock; only
 * an explicit material issue on a released order does.
 */
class ManufacturingService
{
    public const TYPES = ['raw_material', 'component', 'semi_finished', 'finished_product', 'packaging', 'consumable', 'by_product'];

    public function __construct(
        private EntitlementService $entitlements,
        private InventoryService $inventory,
        private AccountingPostingService $posting,
        private JournalService $journals,
    ) {}

    // ------------------------------------------------------------------
    // Guards
    // ------------------------------------------------------------------

    public function requireProduction(Tenant $tenant, User $actor): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'production')) {
            throw new AuthorizationException('The production module is not enabled for this tenant.');
        }
    }

    public function requirePermission(User $actor, string $key): void
    {
        if ($actor->canManageTenant() || $actor->hasPermission($key)) {
            return;
        }
        throw new AuthorizationException('You do not have permission to perform this manufacturing action.');
    }

    /** View access: managers, manufacturing.view, or cost viewers (for MRP/costing screens). */
    private function requireView(User $actor): void
    {
        if ($actor->canManageTenant() || $actor->hasPermission('manufacturing.view') || $actor->hasPermission('manufacturing.cost.view')) {
            return;
        }
        throw new AuthorizationException('You do not have permission to view manufacturing data.');
    }

    private function nextReference(Tenant $tenant, string $model, string $prefix): string
    {
        $max = $model::where('tenant_id', $tenant->id)->lockForUpdate()->max('id') ?? 0;

        return $prefix.'-'.str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }

    private function product(Tenant $tenant, int $id): Product
    {
        return Product::where('tenant_id', $tenant->id)->findOrFail($id);
    }

    /** Factor converting a quantity in $unit into the product's base unit. */
    public function unitFactor(Unit $unit, Product $product): float
    {
        if ((int) $unit->id === (int) $product->unit_id) {
            return 1.0;
        }
        if ((int) $unit->base_unit_id === (int) $product->unit_id) {
            return (float) $unit->conversion_factor;
        }
        $productUnit = $product->unitModel;
        if ($productUnit && (int) $productUnit->base_unit_id === (int) $unit->id && (float) $productUnit->conversion_factor > 0) {
            return 1.0 / (float) $productUnit->conversion_factor;
        }
        throw ValidationException::withMessages(['unit_id' => 'Unit '.$unit->name.' cannot convert to the product unit.']);
    }

    public function setManufacturingType(Tenant $tenant, User $actor, int $productId, ?string $type): Product
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.manage');
        if ($type !== null && ! in_array($type, self::TYPES, true)) {
            throw ValidationException::withMessages(['manufacturing_type' => 'Invalid manufacturing type.']);
        }
        $product = $this->product($tenant, $productId);
        $before = $product->manufacturing_type;
        $product->update(['manufacturing_type' => $type]);
        AuditService::log('manufacturing.product_classified', $tenant->id, $actor, Product::class, $product->id, ['manufacturing_type' => $before], ['manufacturing_type' => $type]);

        return $product->fresh();
    }

    // ------------------------------------------------------------------
    // Bill of materials
    // ------------------------------------------------------------------

    public function createBom(Tenant $tenant, User $actor, array $data): Bom
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.bom.manage');
        $product = $this->product($tenant, (int) $data['product_id']);
        $lines = $data['lines'] ?? [];
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'A bill of materials needs at least one component line.']);
        }
        $this->assertNoCycle($tenant, $product->id, $lines, null);

        return DB::transaction(function () use ($tenant, $actor, $product, $data, $lines): Bom {
            $version = (int) ($data['version'] ?? (Bom::where('tenant_id', $tenant->id)->where('product_id', $product->id)->max('version') ?? 0) + 1);
            $bom = Bom::create([
                'tenant_id' => $tenant->id, 'reference' => $this->nextReference($tenant, Bom::class, 'BOM'),
                'product_id' => $product->id, 'version' => $version,
                'description' => $data['description'] ?? null,
                'production_quantity' => (float) ($data['production_quantity'] ?? 1),
                'unit_id' => $data['unit_id'] ?? $product->unit_id,
                'effective_from' => $data['effective_from'] ?? now()->toDateString(),
                'effective_to' => $data['effective_to'] ?? null,
                'status' => Bom::DRAFT, 'created_by' => $actor->id,
            ]);
            $this->saveBomLines($tenant, $bom, $lines);
            AuditService::log('manufacturing.bom_created', $tenant->id, $actor, Bom::class, $bom->id, null, ['reference' => $bom->reference, 'version' => $version]);

            return $bom->fresh('lines');
        });
    }

    public function updateBom(Tenant $tenant, User $actor, Bom $bom, array $data): Bom
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.bom.manage');
        $this->assertTenant($tenant, $bom->tenant_id);
        if (! in_array($bom->status, [Bom::DRAFT, Bom::PENDING], true)) {
            throw ValidationException::withMessages(['bom' => 'Only draft or pending BOMs can be edited. Create a new version instead.']);
        }
        if (ProductionOrder::where('tenant_id', $tenant->id)->where('bom_id', $bom->id)->whereNotIn('status', [ProductionOrder::DRAFT, ProductionOrder::CANCELLED])->exists()) {
            throw ValidationException::withMessages(['bom' => 'This BOM version is used by a released production order and cannot be edited.']);
        }
        $lines = $data['lines'] ?? null;
        if ($lines !== null) {
            $this->assertNoCycle($tenant, $bom->product_id, $lines, $bom->id);
        }

        return DB::transaction(function () use ($tenant, $actor, $bom, $data, $lines): Bom {
            $bom->update(array_filter([
                'description' => $data['description'] ?? $bom->description,
                'production_quantity' => $data['production_quantity'] ?? $bom->production_quantity,
                'effective_from' => $data['effective_from'] ?? $bom->effective_from,
                'effective_to' => $data['effective_to'] ?? $bom->effective_to,
            ], fn ($v) => $v !== null));
            if ($lines !== null) {
                $bom->lines()->delete();
                $this->saveBomLines($tenant, $bom, $lines);
            }
            AuditService::log('manufacturing.bom_updated', $tenant->id, $actor, Bom::class, $bom->id, null, ['reference' => $bom->reference]);

            return $bom->fresh('lines');
        });
    }

    private function saveBomLines(Tenant $tenant, Bom $bom, array $lines): void
    {
        foreach ($lines as $i => $line) {
            $component = $this->product($tenant, (int) $line['product_id']);
            if ((int) $component->id === (int) $bom->product_id) {
                throw ValidationException::withMessages(['lines' => 'A product cannot be a component of its own BOM.']);
            }
            $unitId = (int) ($line['unit_id'] ?? $component->unit_id ?? 0);
            $unit = $unitId > 0 ? Unit::where('tenant_id', $tenant->id)->findOrFail($unitId) : null;
            if ($unit) {
                $this->unitFactor($unit, $component);
            }
            $wastage = (float) ($line['wastage_percent'] ?? 0);
            if ($wastage < 0 || $wastage > 100) {
                throw ValidationException::withMessages(['lines' => 'Wastage percent must be between 0 and 100.']);
            }
            if ((float) $line['quantity'] <= 0) {
                throw ValidationException::withMessages(['lines' => 'Component quantity must be greater than zero.']);
            }
            BomLine::create([
                'tenant_id' => $tenant->id, 'bom_id' => $bom->id, 'product_id' => $component->id,
                'quantity' => (float) $line['quantity'], 'unit_id' => $unit?->id,
                'wastage_percent' => $wastage,
                'substitute_product_id' => ! empty($line['substitute_product_id']) ? $this->product($tenant, (int) $line['substitute_product_id'])->id : null,
                'notes' => $line['notes'] ?? null, 'sort_order' => $i,
            ]);
        }
    }

    /** Reject BOMs whose component graph cycles back to the finished product (directly or through subassemblies). */
    private function assertNoCycle(Tenant $tenant, int $finishedProductId, array $lines, ?int $excludeBomId): void
    {
        $graph = [];
        foreach (Bom::where('tenant_id', $tenant->id)->whereIn('status', [Bom::APPROVED, Bom::ACTIVE])->when($excludeBomId, fn ($q) => $q->where('id', '!=', $excludeBomId))->with('lines')->get() as $bom) {
            $graph[(int) $bom->product_id] = $bom->lines->pluck('product_id')->map(fn ($v) => (int) $v)->all();
        }
        $graph[$finishedProductId] = array_map(fn ($l) => (int) $l['product_id'], $lines);
        $stack = [$finishedProductId];
        $seen = [];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (isset($seen[$node])) {
                continue;
            }
            $seen[$node] = true;
            foreach ($graph[$node] ?? [] as $next) {
                if ($next === $finishedProductId && $node !== $finishedProductId) {
                    throw ValidationException::withMessages(['lines' => 'Circular bill of materials: a component ultimately requires the finished product itself.']);
                }
                $stack[] = $next;
            }
        }
    }

    public function transitionBom(Tenant $tenant, User $actor, Bom $bom, string $action): Bom
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.bom.manage');
        $this->assertTenant($tenant, $bom->tenant_id);

        return DB::transaction(function () use ($tenant, $actor, $bom, $action): Bom {
            $from = $bom->status;
            if ($action === 'submit' && $from === Bom::DRAFT) {
                $bom->update(['status' => Bom::PENDING]);
            } elseif ($action === 'approve' && in_array($from, [Bom::DRAFT, Bom::PENDING], true)) {
                $bom->update(['status' => Bom::APPROVED, 'approved_by' => $actor->id, 'approved_at' => now()]);
            } elseif ($action === 'activate' && $from === Bom::APPROVED) {
                Bom::where('tenant_id', $tenant->id)->where('product_id', $bom->product_id)->where('status', Bom::ACTIVE)->where('id', '!=', $bom->id)->update(['status' => Bom::ARCHIVED]);
                $bom->update(['status' => Bom::ACTIVE]);
            } elseif ($action === 'archive' && in_array($from, [Bom::APPROVED, Bom::ACTIVE], true)) {
                $bom->update(['status' => Bom::ARCHIVED]);
            } else {
                throw ValidationException::withMessages(['bom' => "Cannot {$action} a BOM in status {$from}."]);
            }
            AuditService::log('manufacturing.bom_'.$action, $tenant->id, $actor, Bom::class, $bom->id, ['status' => $from], ['status' => $bom->status]);

            return $bom->fresh();
        });
    }

    public function copyBomAsNewVersion(Tenant $tenant, User $actor, Bom $bom): Bom
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.bom.manage');
        $this->assertTenant($tenant, $bom->tenant_id);

        return DB::transaction(function () use ($tenant, $actor, $bom): Bom {
            $version = (Bom::where('tenant_id', $tenant->id)->where('product_id', $bom->product_id)->max('version') ?? 0) + 1;
            $copy = Bom::create([
                'tenant_id' => $tenant->id, 'reference' => $this->nextReference($tenant, Bom::class, 'BOM'),
                'product_id' => $bom->product_id, 'version' => $version,
                'description' => $bom->description, 'production_quantity' => $bom->production_quantity,
                'unit_id' => $bom->unit_id, 'effective_from' => now()->toDateString(),
                'status' => Bom::DRAFT, 'created_by' => $actor->id,
            ]);
            foreach ($bom->lines as $line) {
                BomLine::create($line->only(['tenant_id', 'product_id', 'quantity', 'unit_id', 'wastage_percent', 'substitute_product_id', 'notes', 'sort_order']) + ['bom_id' => $copy->id]);
            }
            AuditService::log('manufacturing.bom_versioned', $tenant->id, $actor, Bom::class, $copy->id, null, ['from_version' => $bom->version, 'version' => $version]);

            return $copy->fresh('lines');
        });
    }

    public function activeBomFor(Tenant $tenant, int $productId): ?Bom
    {
        return Bom::where('tenant_id', $tenant->id)->where('product_id', $productId)->where('status', Bom::ACTIVE)->orderByDesc('version')->first();
    }

    /** Immutable snapshot of a BOM at release time: released orders never see later BOM edits. */
    public function snapshotBom(Bom $bom): array
    {
        return [
            'bom_id' => $bom->id, 'reference' => $bom->reference, 'version' => $bom->version,
            'production_quantity' => (float) $bom->production_quantity,
            'lines' => $bom->lines->map(fn (BomLine $l) => [
                'product_id' => $l->product_id, 'quantity' => (float) $l->quantity,
                'unit_id' => $l->unit_id, 'wastage_percent' => (float) $l->wastage_percent,
                'substitute_product_id' => $l->substitute_product_id,
            ])->all(),
        ];
    }

    /**
     * Explode a BOM (or snapshot) into flat base-unit requirements,
     * expanding subassemblies that have their own active BOM.
     * Returns [product_id => quantity].
     */
    public function explodeBom(Tenant $tenant, array $snapshot, float $outputQty, int $depth = 0, array $path = []): array
    {
        if ($depth > 10) {
            throw ValidationException::withMessages(['bom' => 'Bill of materials nesting is too deep (over 10 levels).']);
        }
        $scale = (float) ($snapshot['production_quantity'] ?? 1) > 0 ? $outputQty / (float) ($snapshot['production_quantity'] ?? 1) : $outputQty;
        $requirements = [];
        foreach ($snapshot['lines'] as $line) {
            $product = $this->product($tenant, (int) $line['product_id']);
            $unit = Unit::find($line['unit_id']);
            $qty = (float) $line['quantity'] * $scale * (1 + ((float) ($line['wastage_percent'] ?? 0) / 100));
            if ($unit) {
                $qty *= $this->unitFactor($unit, $product);
            }
            if (in_array($product->id, $path, true)) {
                throw ValidationException::withMessages(['bom' => 'Circular bill of materials detected during explosion.']);
            }
            $sub = $this->activeBomFor($tenant, $product->id);
            if ($sub && $product->manufacturing_type === 'semi_finished') {
                $nested = $this->explodeBom($tenant, $this->snapshotBom($sub), $qty, $depth + 1, [...$path, $product->id]);
                foreach ($nested as $pid => $nqty) {
                    $requirements[$pid] = ($requirements[$pid] ?? 0) + $nqty;
                }
            } else {
                $requirements[$product->id] = ($requirements[$product->id] ?? 0) + $qty;
            }
        }

        return $requirements;
    }

    public function unitCostFor(Tenant $tenant, Product $product): string
    {
        $avg = StockBalance::where('tenant_id', $tenant->id)->where('product_id', $product->id)->where('quantity', '>', 0)->avg('average_cost');

        return number_format((float) ($avg ?? $product->purchase_price ?? 0), 4, '.', '');
    }

    // ------------------------------------------------------------------
    // Production planning and MRP
    // ------------------------------------------------------------------

    public function createPlan(Tenant $tenant, User $actor, array $data): ProductionPlan
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.plan.manage');
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['warehouse_id']);
        $product = $this->product($tenant, (int) $data['product_id']);

        return DB::transaction(function () use ($tenant, $actor, $product, $data): ProductionPlan {
            $plan = ProductionPlan::create([
                'tenant_id' => $tenant->id, 'reference' => $this->nextReference($tenant, ProductionPlan::class, 'PLAN'),
                'product_id' => $product->id, 'planned_quantity' => (float) $data['planned_quantity'],
                'required_date' => $data['required_date'] ?? null, 'branch_id' => (int) $data['branch_id'],
                'warehouse_id' => (int) $data['warehouse_id'],
                'bom_id' => ! empty($data['bom_id']) ? Bom::where('tenant_id', $tenant->id)->findOrFail((int) $data['bom_id'])->id : null,
                'priority' => $data['priority'] ?? 'normal', 'notes' => $data['notes'] ?? null,
                'status' => ProductionPlan::DRAFT, 'created_by' => $actor->id,
            ]);
            AuditService::log('manufacturing.plan_created', $tenant->id, $actor, ProductionPlan::class, $plan->id, null, ['reference' => $plan->reference]);

            return $plan;
        });
    }

    public function transitionPlan(Tenant $tenant, User $actor, ProductionPlan $plan, string $action): ProductionPlan
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.plan.manage');
        $this->assertTenant($tenant, $plan->tenant_id);

        return DB::transaction(function () use ($tenant, $actor, $plan, $action): ProductionPlan {
            $from = $plan->status;
            $allowed = ['submit' => [ProductionPlan::DRAFT, ProductionPlan::SUBMITTED], 'approve' => [ProductionPlan::DRAFT, ProductionPlan::SUBMITTED, ProductionPlan::APPROVED], 'cancel' => [ProductionPlan::DRAFT, ProductionPlan::SUBMITTED, ProductionPlan::APPROVED]];
            $to = ['submit' => ProductionPlan::SUBMITTED, 'approve' => ProductionPlan::APPROVED, 'cancel' => ProductionPlan::CANCELLED][$action] ?? null;
            if ($to === null || ! in_array($from, $allowed[$action], true)) {
                throw ValidationException::withMessages(['plan' => "Cannot {$action} a plan in status {$from}."]);
            }
            $plan->update(['status' => $to]);
            AuditService::log('manufacturing.plan_'.$action, $tenant->id, $actor, ProductionPlan::class, $plan->id, ['status' => $from], ['status' => $to]);

            return $plan->fresh();
        });
    }

    /** A plan release creates an order. It never reserves or consumes stock. */
    public function releasePlan(Tenant $tenant, User $actor, ProductionPlan $plan): ProductionOrder
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.plan.manage');
        $this->assertTenant($tenant, $plan->tenant_id);
        if ($plan->status !== ProductionPlan::APPROVED) {
            throw ValidationException::withMessages(['plan' => 'Only an approved plan can be released.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $plan): ProductionOrder {
            $order = $this->createOrderRecord($tenant, $actor, [
                'production_plan_id' => $plan->id, 'product_id' => $plan->product_id,
                'bom_id' => $plan->bom_id, 'planned_quantity' => (float) $plan->planned_quantity,
                'branch_id' => $plan->branch_id, 'warehouse_id' => $plan->warehouse_id,
                'planned_finish' => $plan->required_date, 'notes' => $plan->notes,
            ], ProductionOrder::RELEASED);
            $plan->update(['status' => ProductionPlan::RELEASED]);
            AuditService::log('manufacturing.plan_released', $tenant->id, $actor, ProductionPlan::class, $plan->id, ['status' => ProductionPlan::APPROVED], ['status' => ProductionPlan::RELEASED, 'order_id' => $order->id]);

            return $order;
        });
    }

    /**
     * Material requirements for a plan or order: exploded quantities
     * against on-hand and reserved stock, with shortages and the
     * purchase quantity suggested to cover them. Read-only: nothing
     * is reserved or consumed by calling this.
     */
    public function materialRequirements(Tenant $tenant, User $actor, ProductionPlan|ProductionOrder $source): array
    {
        $this->requireProduction($tenant, $actor);
        $this->requireView($actor);
        if ($source instanceof ProductionPlan) {
            $bom = $source->bom ?? $this->activeBomFor($tenant, $source->product_id);
            if (! $bom) {
                throw ValidationException::withMessages(['bom' => 'No bill of materials is available for this product.']);
            }
            $requirements = $this->explodeBom($tenant, $this->snapshotBom($bom), (float) $source->planned_quantity);
            $branchId = $source->branch_id;
            $warehouseId = $source->warehouse_id;
        } else {
            $requirements = $this->explodeBom($tenant, $source->bom_snapshot, (float) $source->planned_quantity);
            $branchId = $source->branch_id;
            $warehouseId = $source->warehouse_id;
        }
        $rows = [];
        foreach ($requirements as $productId => $qty) {
            $product = $this->product($tenant, $productId);
            $balances = StockBalance::where('tenant_id', $tenant->id)->where('product_id', $productId)
                ->where('branch_id', $branchId)->where('warehouse_id', $warehouseId)->get();
            $onHand = $balances->sum(fn ($b) => (float) $b->quantity);
            $reserved = $balances->sum(fn ($b) => (float) $b->reserved_quantity);
            $available = $onHand - $reserved;
            $shortage = max(0, $qty - $available);
            $rows[] = [
                'product' => $product, 'required' => round($qty, 4), 'on_hand' => round($onHand, 4),
                'reserved' => round($reserved, 4), 'available' => round($available, 4),
                'shortage' => round($shortage, 4), 'suggested_purchase' => round($shortage, 4),
                'unit_cost' => $this->unitCostFor($tenant, $product),
            ];
        }

        return $rows;
    }

    public function plannedCost(Tenant $tenant, User $actor, ProductionPlan|ProductionOrder $source): array
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.cost.view');
        $requirements = $this->materialRequirements($tenant, $actor, $source);
        $total = '0';
        $lines = [];
        foreach ($requirements as $row) {
            $lineCost = bcmul((string) $row['required'], $row['unit_cost'], 2);
            $total = bcadd($total, $lineCost, 2);
            $lines[] = ['product' => $row['product'], 'quantity' => $row['required'], 'unit_cost' => $row['unit_cost'], 'line_cost' => $lineCost];
        }
        $qty = (float) ($source->planned_quantity ?? $source->planned_quantity);
        $unit = $qty > 0 ? bcdiv($total, (string) $qty, 4) : '0';

        return ['lines' => $lines, 'total' => $total, 'unit_cost' => $unit, 'quantity' => $qty];
    }

    // ------------------------------------------------------------------
    // Production orders
    // ------------------------------------------------------------------

    public function createOrder(Tenant $tenant, User $actor, array $data): ProductionOrder
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.order.manage');
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        BranchAccess::assertCanAccessWarehouse($actor, (int) $data['warehouse_id']);

        return DB::transaction(function () use ($tenant, $actor, $data): ProductionOrder {
            return $this->createOrderRecord($tenant, $actor, $data, ProductionOrder::DRAFT);
        });
    }

    private function createOrderRecord(Tenant $tenant, User $actor, array $data, string $status): ProductionOrder
    {
        $product = $this->product($tenant, (int) $data['product_id']);
        $bom = ! empty($data['bom_id']) ? Bom::where('tenant_id', $tenant->id)->findOrFail((int) $data['bom_id']) : $this->activeBomFor($tenant, $product->id);
        if (! $bom) {
            throw ValidationException::withMessages(['bom' => 'A bill of materials is required to create a production order.']);
        }
        if ($status === ProductionOrder::RELEASED && ! in_array($bom->status, [Bom::APPROVED, Bom::ACTIVE], true)) {
            throw ValidationException::withMessages(['bom' => 'Only an approved or active BOM can be released into production.']);
        }
        $order = ProductionOrder::create([
            'tenant_id' => $tenant->id, 'reference' => $this->nextReference($tenant, ProductionOrder::class, 'PO'),
            'production_plan_id' => $data['production_plan_id'] ?? null, 'product_id' => $product->id,
            'bom_id' => $bom->id, 'bom_snapshot' => $this->snapshotBom($bom),
            'planned_quantity' => (float) $data['planned_quantity'],
            'branch_id' => (int) $data['branch_id'], 'warehouse_id' => (int) $data['warehouse_id'],
            'planned_start' => $data['planned_start'] ?? null, 'planned_finish' => $data['planned_finish'] ?? null,
            'supervisor_id' => $data['supervisor_id'] ?? $actor->id,
            'status' => $status, 'created_by' => $actor->id,
        ]);
        AuditService::log('manufacturing.order_created', $tenant->id, $actor, ProductionOrder::class, $order->id, null, ['reference' => $order->reference, 'bom_version' => $bom->version]);

        return $order->fresh();
    }

    public function transitionOrder(Tenant $tenant, User $actor, ProductionOrder $order, string $action): ProductionOrder
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.order.manage');
        $this->assertTenant($tenant, $order->tenant_id);
        BranchAccess::assertCanAccessBranch($actor, $order->branch_id);

        return DB::transaction(function () use ($tenant, $actor, $order, $action): ProductionOrder {
            $from = $order->status;
            $order = ProductionOrder::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($order->id);
            if ($action === 'approve' && $from === ProductionOrder::DRAFT) {
                $order->update(['status' => ProductionOrder::APPROVED]);
            } elseif ($action === 'release' && in_array($from, [ProductionOrder::DRAFT, ProductionOrder::APPROVED], true)) {
                if (! $order->bom_snapshot) {
                    $order->update(['bom_snapshot' => $this->snapshotBom($order->bom)]);
                }
                $order->update(['status' => ProductionOrder::RELEASED]);
            } elseif ($action === 'start' && $from === ProductionOrder::RELEASED) {
                $order->update(['status' => ProductionOrder::IN_PROGRESS, 'actual_start' => now()]);
                ProductionLog::create(['tenant_id' => $tenant->id, 'production_order_id' => $order->id, 'log_type' => 'start', 'recorded_by' => $actor->id, 'recorded_at' => now()]);
            } elseif ($action === 'cancel' && ! in_array($from, [ProductionOrder::COMPLETED, ProductionOrder::CANCELLED], true)) {
                // Cancelling with materials still consumed would strand
                // their value in WIP with no completion left to absorb
                // it. Return issued materials first.
                $issued = (float) $order->issues()->where('kind', MaterialIssue::ISSUE)->sum('quantity')
                    - (float) $order->issues()->where('kind', MaterialIssue::RETURN)->sum('quantity');
                if ($issued > 0.0001) {
                    throw ValidationException::withMessages(['order' => 'Return all issued materials before cancelling this production order.']);
                }
                $order->update(['status' => ProductionOrder::CANCELLED]);
            } else {
                throw ValidationException::withMessages(['order' => "Cannot {$action} a production order in status {$from}."]);
            }
            AuditService::log('manufacturing.order_'.$action, $tenant->id, $actor, ProductionOrder::class, $order->id, ['status' => $from], ['status' => $order->status]);

            return $order->fresh();
        });
    }

    /** Remaining quantity that may still be issued, per BOM snapshot line (base units). */
    public function remainingRequired(ProductionOrder $order): array
    {
        $snapshot = $order->bom_snapshot ?? [];
        $scale = (float) ($snapshot['production_quantity'] ?? 1) > 0 ? (float) $order->planned_quantity / (float) ($snapshot['production_quantity'] ?? 1) : (float) $order->planned_quantity;
        $remaining = [];
        foreach ($snapshot['lines'] ?? [] as $line) {
            $pid = (int) $line['product_id'];
            $product = Product::find($pid);
            $unit = Unit::find($line['unit_id']);
            $qty = (float) $line['quantity'] * $scale * (1 + ((float) ($line['wastage_percent'] ?? 0) / 100));
            if ($unit && $product) {
                $qty *= $this->unitFactor($unit, $product);
            }
            $remaining[$pid] = ($remaining[$pid] ?? 0) + $qty;
        }
        foreach ($order->issues()->get() as $issue) {
            $sign = $issue->kind === MaterialIssue::RETURN ? 1 : -1;
            $remaining[(int) $issue->product_id] = ($remaining[(int) $issue->product_id] ?? 0) + $sign * (float) $issue->quantity;
        }

        return $remaining;
    }

    // ------------------------------------------------------------------
    // Material issues and returns
    // ------------------------------------------------------------------

    public function issueMaterial(Tenant $tenant, User $actor, ProductionOrder $order, array $lines, array $meta = []): array
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.material.issue');
        $this->assertTenant($tenant, $order->tenant_id);
        BranchAccess::assertCanAccessBranch($actor, $order->branch_id);
        BranchAccess::assertCanAccessWarehouse($actor, $order->warehouse_id);
        if (! $order->isOpen()) {
            $hasActiveRework = \App\Models\ReworkOrder::where('tenant_id', $tenant->id)->where('production_order_id', $order->id)->whereIn('status', [ReworkOrder::DRAFT, ReworkOrder::IN_PROGRESS])->exists();
            if (! $hasActiveRework) {
                throw ValidationException::withMessages(['order' => 'Materials can only be issued to a released or in-progress production order.']);
            }
        }
        $idempotencyKey = $meta['idempotency_key'] ?? null;
        if ($idempotencyKey) {
            $existing = MaterialIssue::where('tenant_id', $tenant->id)->where('idempotency_key', 'like', $idempotencyKey.':line:%')->where('kind', MaterialIssue::ISSUE)->get();
            if ($existing->isNotEmpty()) {
                return $existing->all();
            }
        }

        return DB::transaction(function () use ($tenant, $actor, $order, $lines, $meta, $idempotencyKey): array {
            $locked = ProductionOrder::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($order->id);
            // Replay re-check inside the transaction, after the row lock:
            // the pre-transaction check can miss a concurrent issue that
            // had not committed yet. The loser returns the winner's
            // issues instead of failing the requirement gate below.
            if ($idempotencyKey) {
                $replay = MaterialIssue::where('tenant_id', $tenant->id)->where('idempotency_key', 'like', $idempotencyKey.':line:%')->where('kind', MaterialIssue::ISSUE)->get();
                if ($replay->isNotEmpty()) {
                    return $replay->all();
                }
            }
            $remaining = $this->remainingRequired($locked);
            $snapshotIds = array_map(fn ($l) => (int) $l['product_id'], $locked->bom_snapshot['lines'] ?? []);
            $issues = [];
            foreach ($lines as $i => $line) {
                $product = $this->product($tenant, (int) $line['product_id']);
                $qty = (float) $line['quantity'];
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'Issue quantity must be greater than zero.']);
                }
                $inSnapshot = in_array($product->id, $snapshotIds, true);
                $requirementKey = $product->id;
                $isSubstitute = false;
                foreach ($locked->bom_snapshot['lines'] ?? [] as $snap) {
                    if ((int) ($snap['substitute_product_id'] ?? 0) === $product->id) {
                        $isSubstitute = true;
                        $requirementKey = (int) $snap['product_id'];
                        break;
                    }
                }
                if (! $inSnapshot && ! $isSubstitute) {
                    throw ValidationException::withMessages(['product' => "Product {$product->name} is not in the released BOM snapshot for this order."]);
                }
                $allowed = $remaining[$requirementKey] ?? 0;
                if ($qty > $allowed + 0.0001) {
                    throw ValidationException::withMessages(['quantity' => "Issue of {$qty} exceeds the remaining BOM requirement of {$allowed} for {$product->name}."]);
                }
                $batchId = ! empty($line['batch_id']) ? (int) $line['batch_id'] : null;
                if ($batchId) {
                    $batch = Batch::where('tenant_id', $tenant->id)->findOrFail($batchId);
                    $this->inventory->assertBatchUsable($batch, StockMovement::PRODUCTION_OUT);
                }
                $issue = MaterialIssue::create([
                    'tenant_id' => $tenant->id, 'reference' => $this->nextReference($tenant, MaterialIssue::class, 'MI'),
                    'production_order_id' => $locked->id, 'product_id' => $product->id,
                    'variant_id' => 0, 'batch_id' => $batchId, 'quantity' => $qty,
                    'unit_id' => $product->unit_id, 'warehouse_id' => $locked->warehouse_id,
                    'issue_date' => $meta['issue_date'] ?? now()->toDateString(),
                    'issued_by' => $actor->id, 'received_by' => $meta['received_by'] ?? null,
                    'notes' => $line['notes'] ?? null, 'kind' => MaterialIssue::ISSUE,
                    'idempotency_key' => $idempotencyKey ? $idempotencyKey.':line:'.$i : null,
                ]);
                $movements = $this->inventory->stockOut($tenant, $actor, [
                    'branch_id' => $locked->branch_id, 'warehouse_id' => $locked->warehouse_id,
                    'movement_type' => StockMovement::PRODUCTION_OUT,
                    'reference_type' => MaterialIssue::class, 'reference_id' => $issue->id,
                    'allow_negative_stock' => false,
                    'idempotency_key' => $idempotencyKey ? $idempotencyKey.':stock:'.$i : null,
                    'lines' => [['product_id' => $product->id, 'variant_id' => 0, 'quantity' => $qty, 'batch_id' => $batchId, 'reason' => 'Production '.$locked->reference]],
                ]);
                $cost = '0';
                foreach ($movements as $movement) {
                    $cost = bcadd($cost, (string) $movement->total_cost, 2);
                }
                ProductionCost::create([
                    'tenant_id' => $tenant->id, 'production_order_id' => $locked->id,
                    'cost_type' => ProductionCost::MATERIAL, 'description' => 'Material issue '.$issue->reference,
                    'amount' => $cost, 'is_estimate' => false, 'source' => 'material', 'created_by' => $actor->id,
                ]);
                $issue->update(['journal_entry_id' => $this->postConsumption($tenant, $actor, $issue, $cost)]);
                $remaining[$requirementKey] = $allowed - $qty;
                $issues[] = $issue->fresh();
            }
            AuditService::log('manufacturing.material_issued', $tenant->id, $actor, ProductionOrder::class, $locked->id, null, ['lines' => count($issues)]);

            return $issues;
        });
    }

    private function postConsumption(Tenant $tenant, User $actor, MaterialIssue $issue, string $value): ?int
    {
        $before = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', MaterialIssue::class)->where('source_id', $issue->id)->where('status', JournalEntry::POSTED)->first();
        $this->posting->postMaterialConsumption($issue, $value, $actor);
        $after = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', MaterialIssue::class)->where('source_id', $issue->id)->where('status', JournalEntry::POSTED)->first();

        return $after?->id ?? $before?->id;
    }

    public function returnMaterial(Tenant $tenant, User $actor, ProductionOrder $order, array $lines, array $meta = []): array
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.material.issue');
        $this->assertTenant($tenant, $order->tenant_id);
        BranchAccess::assertCanAccessBranch($actor, $order->branch_id);
        if (! $order->isOpen()) {
            throw ValidationException::withMessages(['order' => 'Materials can only be returned to an open production order.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $order, $lines, $meta): array {
            $locked = ProductionOrder::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($order->id);
            $issued = [];
            foreach ($locked->issues()->where('kind', MaterialIssue::ISSUE)->get() as $issue) {
                $issued[(int) $issue->product_id] = ($issued[(int) $issue->product_id] ?? 0) + (float) $issue->quantity;
            }
            foreach ($locked->issues()->where('kind', MaterialIssue::RETURN)->get() as $issue) {
                $issued[(int) $issue->product_id] = ($issued[(int) $issue->product_id] ?? 0) - (float) $issue->quantity;
            }
            $returns = [];
            foreach ($lines as $line) {
                $product = $this->product($tenant, (int) $line['product_id']);
                $qty = (float) $line['quantity'];
                if ($qty <= 0 || $qty > ($issued[$product->id] ?? 0) + 0.0001) {
                    throw ValidationException::withMessages(['quantity' => "Return of {$qty} exceeds the net issued quantity for {$product->name}."]);
                }
                $return = MaterialIssue::create([
                    'tenant_id' => $tenant->id, 'reference' => $this->nextReference($tenant, MaterialIssue::class, 'MI'),
                    'production_order_id' => $locked->id, 'product_id' => $product->id,
                    'variant_id' => 0, 'batch_id' => $line['batch_id'] ?? null, 'quantity' => $qty,
                    'unit_id' => $product->unit_id, 'warehouse_id' => $locked->warehouse_id,
                    'issue_date' => $meta['issue_date'] ?? now()->toDateString(),
                    'issued_by' => $actor->id, 'notes' => $line['notes'] ?? null, 'kind' => MaterialIssue::RETURN,
                ]);
                $movements = $this->inventory->stockIn($tenant, $actor, [
                    'branch_id' => $locked->branch_id, 'warehouse_id' => $locked->warehouse_id,
                    'movement_type' => StockMovement::PRODUCTION_RETURN,
                    'reference_type' => MaterialIssue::class, 'reference_id' => $return->id,
                    'lines' => [['product_id' => $product->id, 'variant_id' => 0, 'quantity' => $qty, 'batch_id' => $line['batch_id'] ?? null, 'unit_cost' => $this->unitCostFor($tenant, $product), 'reason' => 'Material return '.$locked->reference]],
                ]);
                $value = '0';
                foreach ($movements as $movement) {
                    $value = bcadd($value, (string) $movement->total_cost, 2);
                }
                $this->posting->postMaterialReturn($return, $value, $actor);
                $journal = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', MaterialIssue::class)->where('source_id', $return->id)->where('status', JournalEntry::POSTED)->first();
                $return->update(['journal_entry_id' => $journal?->id]);
                $returns[] = $return->fresh();
            }
            AuditService::log('manufacturing.material_returned', $tenant->id, $actor, ProductionOrder::class, $locked->id, null, ['lines' => count($returns)]);

            return $returns;
        });
    }

    // ------------------------------------------------------------------
    // Execution logs
    // ------------------------------------------------------------------

    public function logProgress(Tenant $tenant, User $actor, ProductionOrder $order, string $type, array $data = []): ProductionLog
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.production.execute');
        $this->assertTenant($tenant, $order->tenant_id);
        if (! $order->isOpen()) {
            throw ValidationException::withMessages(['order' => 'Progress can only be logged on an open production order.']);
        }
        if (! in_array($type, ['start', 'progress', 'wastage', 'downtime', 'note'], true)) {
            throw ValidationException::withMessages(['type' => 'Invalid log type.']);
        }
        $log = ProductionLog::create([
            'tenant_id' => $tenant->id, 'production_order_id' => $order->id, 'log_type' => $type,
            'quantity_produced' => $data['quantity_produced'] ?? null, 'notes' => $data['notes'] ?? null,
            'recorded_by' => $actor->id, 'recorded_at' => now(),
        ]);
        AuditService::log('manufacturing.progress_logged', $tenant->id, $actor, ProductionOrder::class, $order->id, null, ['type' => $type]);

        return $log;
    }

    private function assertTenant(Tenant $tenant, int $recordTenantId): void
    {
        if ((int) $tenant->id !== $recordTenantId) {
            throw new AuthorizationException('Record belongs to another tenant.');
        }
    }

    // ------------------------------------------------------------------
    // Finished-goods completion, costing, variance, correction
    // ------------------------------------------------------------------

    /** Net material cost consumed by an order (issues minus returns), from ledger movement totals. */
    public function consumedMaterialCost(ProductionOrder $order): string
    {
        $issueIds = $order->issues()->pluck('id')->all();
        if ($issueIds === []) {
            return '0';
        }
        $total = StockMovement::where('tenant_id', $order->tenant_id)
            ->where('reference_type', MaterialIssue::class)->whereIn('reference_id', $issueIds)
            ->sum('total_cost');

        return number_format((float) $total, 2, '.', '');
    }

    /** Actual (non-estimate) non-material costs recorded against the order. */
    public function actualOtherCosts(ProductionOrder $order): string
    {
        $total = $order->costs()->where('is_estimate', false)->where('cost_type', '!=', ProductionCost::MATERIAL)->sum('amount');

        return number_format((float) $total, 2, '.', '');
    }

    /** Cost already absorbed by earlier completions and scrap records. Corrected completions and rework recoveries are excluded: a corrected completion's finished-goods journal was reversed (its value is back in WIP), and a recovery credits the scrap account, never WIP. Only completion-linked scrap (rejected output) left WIP; standalone warehouse scrap credits Inventory and is excluded too. */
    public function allocatedCost(ProductionOrder $order): string
    {
        $completions = $order->completions()->where('is_corrected', false)->where('is_recovery', false)->sum('total_cost');
        $scrap = $order->scrapRecords()->whereNotNull('production_completion_id')->sum('cost_amount');

        return bcadd(number_format((float) $completions, 2, '.', ''), number_format((float) $scrap, 2, '.', ''), 2);
    }

    /**
     * Cost still sitting in WIP for this order: consumed materials plus
     * actual other costs, less what completions and scrap absorbed.
     * Estimates are excluded by construction.
     */
    public function remainingWipCost(ProductionOrder $order): string
    {
        $wip = bcadd($this->consumedMaterialCost($order), $this->actualOtherCosts($order), 2);

        return bcsub($wip, $this->allocatedCost($order), 2);
    }

    public function variance(Tenant $tenant, User $actor, ProductionOrder $order): array
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.cost.view');
        $planned = $this->plannedCost($tenant, $actor, $order);
        $actualTotal = bcadd($this->consumedMaterialCost($order), $this->actualOtherCosts($order), 2);
        $produced = (float) $order->produced_quantity;
        $actualUnit = $produced > 0 ? bcdiv($actualTotal, (string) $produced, 4) : '0';
        $plannedUnit = $planned['unit_cost'];
        // Material usage variance: issued vs BOM-required (with wastage) at planned unit costs.
        $usageVariance = '0';
        $snapshot = $order->bom_snapshot ?? [];
        $scale = (float) ($snapshot['production_quantity'] ?? 1) > 0 ? (float) $order->planned_quantity / (float) ($snapshot['production_quantity'] ?? 1) : (float) $order->planned_quantity;
        foreach ($snapshot['lines'] ?? [] as $line) {
            $product = Product::find((int) $line['product_id']);
            if (! $product) {
                continue;
            }
            $required = (float) $line['quantity'] * $scale * (1 + ((float) ($line['wastage_percent'] ?? 0) / 100));
            $issued = (float) $order->issues()->where('product_id', $product->id)->where('kind', MaterialIssue::ISSUE)->sum('quantity')
                - (float) $order->issues()->where('product_id', $product->id)->where('kind', MaterialIssue::RETURN)->sum('quantity');
            $usageVariance = bcadd($usageVariance, bcmul(number_format($issued - $required, 4, '.', ''), $this->unitCostFor($tenant, $product), 2), 2);
        }

        return [
            'planned_total' => $planned['total'], 'planned_unit' => $plannedUnit,
            'actual_total' => $actualTotal, 'actual_unit' => $actualUnit,
            'total_variance' => bcsub($actualTotal, $planned['total'], 2),
            'unit_variance' => bcsub($actualUnit, $plannedUnit, 4),
            'material_usage_variance' => $usageVariance,
        ];
    }

    /**
     * Record a finished-goods completion. Transactional and duplicate
     * protected: the same idempotency key returns the existing
     * completion, and the order row is locked for the whole operation.
     * Good quantity enters stock through the ledger; rejected and
     * damaged quantities never enter stock and are recorded as scrap.
     */
    public function completeProduction(Tenant $tenant, User $actor, ProductionOrder $order, array $data, ?string $idempotencyKey = null): ProductionCompletion
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.production.execute');
        $this->assertTenant($tenant, $order->tenant_id);
        BranchAccess::assertCanAccessBranch($actor, $order->branch_id);
        if ($idempotencyKey) {
            $existing = ProductionCompletion::where('tenant_id', $tenant->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($tenant, $actor, $order, $data, $idempotencyKey): ProductionCompletion {
            $locked = ProductionOrder::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($order->id);
            // Replay re-check inside the transaction: the pre-transaction
            // check above can miss a concurrent completion that had not
            // committed yet. The row lock serializes the two requests,
            // so the loser now sees the winner's completion and returns
            // it instead of failing the status gate below.
            if ($idempotencyKey) {
                $replay = ProductionCompletion::where('tenant_id', $tenant->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($replay) {
                    return $replay;
                }
            }
            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['order' => 'Only an open production order can be completed.']);
            }
            $good = (float) ($data['quantity_good'] ?? 0);
            $rejected = (float) ($data['quantity_rejected'] ?? 0);
            $damaged = (float) ($data['quantity_damaged'] ?? 0);
            $output = $good + $rejected + $damaged;
            if ($output <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Completion output must be greater than zero.']);
            }
            if ((float) $locked->produced_quantity + $good > (float) $locked->planned_quantity + 0.0001) {
                throw ValidationException::withMessages(['quantity' => 'Good quantity would exceed the planned quantity for this order.']);
            }
            $remaining = $this->remainingWipCost($locked);
            if (bccomp($remaining, '0', 2) < 0) {
                $remaining = '0';
            }
            $unitCost = bcdiv($remaining, number_format($output, 4, '.', ''), 4);
            $scrapValue = bcmul($unitCost, number_format($rejected + $damaged, 4, '.', ''), 2);
            $isFinal = bccomp(number_format((float) $locked->produced_quantity + $good, 4, '.', ''), number_format((float) $locked->planned_quantity, 4, '.', ''), 4) === 0;
            // On the final completion, absorb rounding and any leftover
            // WIP into finished goods so WIP clears for the order.
            $fgValue = $isFinal ? bcsub($remaining, $scrapValue, 2) : bcmul($unitCost, number_format($good, 4, '.', ''), 2);
            if (bccomp($fgValue, '0', 2) < 0) {
                $fgValue = '0';
            }
            $unitCostForRecord = $good > 0 ? bcdiv($fgValue, number_format($good, 4, '.', ''), 4) : $unitCost;

            $qcStatus = $this->completionQcStatus($tenant, $locked);
            $completion = ProductionCompletion::create([
                'tenant_id' => $tenant->id, 'production_order_id' => $locked->id,
                'quantity_good' => $good, 'quantity_rejected' => $rejected, 'quantity_damaged' => $damaged,
                'batch_number' => $data['batch_number'] ?? null,
                'unit_cost' => $unitCostForRecord, 'total_cost' => $fgValue, 'qc_status' => $qcStatus,
                'idempotency_key' => $idempotencyKey, 'completed_by' => $actor->id, 'completed_at' => now(),
            ]);
            if ($good > 0) {
                $product = $this->product($tenant, $locked->product_id);
                $batchStatus = $qcStatus === QualityInspection::PASSED ? Batch::ACTIVE : Batch::QUARANTINED;
                // Batch traceability and QC holds apply to batch-tracked
                // finished goods; other products receive stock without a batch.
                $inboundLine = [
                    'product_id' => $product->id, 'variant_id' => 0, 'quantity' => $good,
                    'unit_cost' => (float) $unitCostForRecord,
                    'reason' => 'Finished goods '.$locked->reference,
                ];
                if ($product->track_batch) {
                    $inboundLine['batch_number'] = $data['batch_number'] ?? 'FG-'.$locked->reference.'-'.$completion->id;
                    $inboundLine['expiry_date'] = $data['expiry_date'] ?? null;
                    $inboundLine['batch_status'] = $batchStatus;
                }
                $movements = $this->inventory->stockIn($tenant, $actor, [
                    'branch_id' => $locked->branch_id, 'warehouse_id' => $locked->warehouse_id,
                    'movement_type' => StockMovement::PRODUCTION_IN,
                    'reference_type' => ProductionCompletion::class, 'reference_id' => $completion->id,
                    'idempotency_key' => $idempotencyKey ? $idempotencyKey.':stock' : null,
                    'lines' => [$inboundLine],
                ]);
                $movement = $movements[0] ?? null;
                if ($movement) {
                    $completion->update(['batch_id' => $movement->batch_id]);
                }
                $this->posting->postFinishedGoods($completion->fresh(), $fgValue, $actor);
                $journal = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', ProductionCompletion::class)->where('source_id', $completion->id)->where('status', JournalEntry::POSTED)->first();
                $completion->update(['journal_entry_id' => $journal?->id]);
            }
            if ($rejected + $damaged > 0 && bccomp($scrapValue, '0', 2) > 0) {
                $scrap = ScrapRecord::create([
                    'tenant_id' => $tenant->id, 'production_order_id' => $locked->id,
                    'production_completion_id' => $completion->id, 'product_id' => $locked->product_id,
                    'quantity' => $rejected + $damaged,
                    'reason' => $rejected > 0 ? 'Rejected output at quality inspection' : 'Damaged output',
                    'cost_amount' => $scrapValue, 'recorded_by' => $actor->id, 'recorded_at' => now(),
                ]);
                $this->posting->postScrap($scrap, $actor);
                $scrapJournal = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', ScrapRecord::class)->where('source_id', $scrap->id)->where('status', JournalEntry::POSTED)->first();
                $scrap->update(['journal_entry_id' => $scrapJournal?->id]);
            }
            $locked->update([
                'produced_quantity' => bcadd((string) $locked->produced_quantity, number_format($good, 4, '.', ''), 4),
                'status' => $isFinal ? ProductionOrder::COMPLETED : ProductionOrder::PARTIALLY_COMPLETED,
                'actual_finish' => $isFinal ? now() : $locked->actual_finish,
            ]);
            ProductionLog::create(['tenant_id' => $tenant->id, 'production_order_id' => $locked->id, 'log_type' => 'progress', 'quantity_produced' => $good, 'notes' => 'Completion: '.$good.' good, '.$rejected.' rejected, '.$damaged.' damaged.', 'recorded_by' => $actor->id, 'recorded_at' => now()]);
            AuditService::log('manufacturing.production_completed', $tenant->id, $actor, ProductionOrder::class, $locked->id, null, ['completion_id' => $completion->id, 'good' => $good, 'total_cost' => $fgValue]);

            return $completion->fresh();
        });
    }

    /** A completion whose output is covered by a blocking QC inspection is held in quarantine; passed output is sellable. */
    private function completionQcStatus(Tenant $tenant, ProductionOrder $order): string
    {
        $blocking = \App\Models\QualityInspection::where('tenant_id', $tenant->id)->where('production_order_id', $order->id)
            ->whereIn('status', [QualityInspection::PENDING, QualityInspection::FAILED, QualityInspection::CONDITIONAL, QualityInspection::REWORK])->orderByDesc('id')->first();
        if ($blocking) {
            return $blocking->status;
        }
        $passed = \App\Models\QualityInspection::where('tenant_id', $tenant->id)->where('production_order_id', $order->id)->where('status', QualityInspection::PASSED)->exists();

        return $passed ? QualityInspection::PASSED : QualityInspection::PENDING;
    }

    /**
     * Controlled correction of a completion: reverses the finished-goods
     * journal (requires accounting.reverse) and removes the received
     * stock through the ledger. The completion record, consumption
     * history and scrap history are never deleted. Materials stay
     * consumed; only the finished-goods receipt is undone.
     */
    public function correctCompletion(Tenant $tenant, User $actor, ProductionCompletion $completion): ProductionCompletion
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.order.manage');
        $this->assertTenant($tenant, $completion->tenant_id);
        if ($completion->is_corrected) {
            throw ValidationException::withMessages(['completion' => 'This completion has already been corrected.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $completion): ProductionCompletion {
            $locked = ProductionCompletion::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($completion->id);
            $order = ProductionOrder::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($locked->production_order_id);
            if ($locked->journal_entry_id) {
                $journal = JournalEntry::findOrFail($locked->journal_entry_id);
                $this->journals->reverse($journal, $actor, ['description' => 'Correction of finished-goods receipt, completion '.$locked->id]);
            }
            if ((float) $locked->quantity_good > 0) {
                $this->inventory->stockOut($tenant, $actor, [
                    'branch_id' => $order->branch_id, 'warehouse_id' => $order->warehouse_id,
                    'movement_type' => StockMovement::PRODUCTION_OUT,
                    'reference_type' => ProductionCompletion::class, 'reference_id' => $locked->id,
                    'allow_negative_stock' => false, 'allow_blocked_batch' => true,
                    'lines' => [['product_id' => $order->product_id, 'variant_id' => 0, 'quantity' => (float) $locked->quantity_good, 'batch_id' => $locked->batch_id, 'reason' => 'Correction of completion '.$locked->id]],
                ]);
                $order->update([
                    'produced_quantity' => bcsub((string) $order->produced_quantity, number_format((float) $locked->quantity_good, 4, '.', ''), 4),
                    'status' => ProductionOrder::PARTIALLY_COMPLETED,
                ]);
            }
            $locked->update(['is_corrected' => true, 'corrected_at' => now()]);
            AuditService::log('manufacturing.completion_corrected', $tenant->id, $actor, ProductionCompletion::class, $locked->id, ['is_corrected' => false], ['is_corrected' => true]);

            return $locked->fresh();
        });
    }

    // ------------------------------------------------------------------
    // Additional costs
    // ------------------------------------------------------------------

    /**
     * Record a labour, packaging, overhead or other cost. Estimates are
     * costing-only and never post to the GL. Actual costs post only
     * when a real source exists (payroll-linked labour, or a cash/bank
     * account); sourceless actual costs are recorded unposted and must
     * be reviewed, never silently treated as posted.
     */
    public function recordCost(Tenant $tenant, User $actor, ProductionOrder $order, array $data): ProductionCost
    {
        $this->requireProduction($tenant, $actor);
        $this->requirePermission($actor, 'manufacturing.manage');
        $this->assertTenant($tenant, $order->tenant_id);
        if (! $order->isOpen() && $order->status !== ProductionOrder::COMPLETED) {
            throw ValidationException::withMessages(['order' => 'Costs can only be recorded on an open or completed production order.']);
        }
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Cost amount must be greater than zero.']);
        }
        if (! in_array($data['cost_type'], [ProductionCost::LABOUR, ProductionCost::PACKAGING, ProductionCost::OVERHEAD, ProductionCost::OTHER], true)) {
            throw ValidationException::withMessages(['cost_type' => 'Invalid cost type.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $order, $data, $amount): ProductionCost {
            $cost = ProductionCost::create([
                'tenant_id' => $tenant->id, 'production_order_id' => $order->id,
                'cost_type' => $data['cost_type'], 'description' => $data['description'] ?? null,
                'amount' => $amount, 'is_estimate' => (bool) ($data['is_estimate'] ?? false),
                'source' => $data['source'] ?? 'manual',
                'employee_id' => $data['employee_id'] ?? null,
                'cash_bank_account_id' => $data['cash_bank_account_id'] ?? null,
                'created_by' => $actor->id,
            ]);
            $this->posting->postProductionCost($cost, $actor);
            $journal = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', ProductionCost::class)->where('source_id', $cost->id)->where('status', JournalEntry::POSTED)->first();
            if ($journal) {
                $cost->update(['journal_entry_id' => $journal->id]);
            }
            AuditService::log('manufacturing.cost_recorded', $tenant->id, $actor, ProductionOrder::class, $order->id, null, ['cost_type' => $cost->cost_type, 'amount' => $amount, 'is_estimate' => $cost->is_estimate, 'posted' => (bool) $journal]);

            return $cost->fresh();
        });
    }

    // ------------------------------------------------------------------
    // Scoped queries (branch access respected for staff)
    // ------------------------------------------------------------------

    public function ordersQuery(Tenant $tenant, User $actor)
    {
        $query = ProductionOrder::where('tenant_id', $tenant->id);
        if (! $actor->canManageTenant()) {
            $query->whereIn('branch_id', $actor->accessibleBranchIds());
        }

        return $query;
    }

    public function plansQuery(Tenant $tenant, User $actor)
    {
        $query = ProductionPlan::where('tenant_id', $tenant->id);
        if (! $actor->canManageTenant()) {
            $query->whereIn('branch_id', $actor->accessibleBranchIds());
        }

        return $query;
    }

    public function issuesQuery(Tenant $tenant, User $actor)
    {
        $query = MaterialIssue::where('tenant_id', $tenant->id);
        if (! $actor->canManageTenant()) {
            $query->whereHas('order', fn ($q) => $q->whereIn('branch_id', $actor->accessibleBranchIds()));
        }

        return $query;
    }

    public function completionsQuery(Tenant $tenant, User $actor)
    {
        $query = ProductionCompletion::where('tenant_id', $tenant->id);
        if (! $actor->canManageTenant()) {
            $query->whereHas('order', fn ($q) => $q->whereIn('branch_id', $actor->accessibleBranchIds()));
        }

        return $query;
    }
}
