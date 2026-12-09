<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\InspectionResult;
use App\Models\JournalEntry;
use App\Models\MaterialIssue;
use App\Models\ProductionCompletion;
use App\Models\ProductionCost;
use App\Models\ProductionOrder;
use App\Models\QualityCheckpoint;
use App\Models\QualityInspection;
use App\Models\QualityTemplate;
use App\Models\ReworkOrder;
use App\Models\ScrapRecord;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quality control for production: inspection templates and
 * checkpoints, inspection records with per-checkpoint results,
 * quarantine/release of finished-goods batches, rework orders, and
 * scrap records. Failed or pending inspections block finished goods
 * from ordinary sale by quarantining their batch; only an authorized
 * passing inspection releases it. Nothing is deleted.
 */
class QualityService
{
    public function __construct(
        private ManufacturingService $manufacturing,
        private InventoryService $inventory,
        private AccountingPostingService $posting,
    ) {}

    private function guard(Tenant $tenant, User $actor): void
    {
        $this->manufacturing->requireProduction($tenant, $actor);
    }

    public function createTemplate(Tenant $tenant, User $actor, array $data): QualityTemplate
    {
        $this->guard($tenant, $actor);
        $this->manufacturing->requirePermission($actor, 'manufacturing.quality.manage');

        return DB::transaction(function () use ($tenant, $actor, $data): QualityTemplate {
            $template = QualityTemplate::create([
                'tenant_id' => $tenant->id, 'name' => $data['name'],
                'stage' => $data['stage'] ?? 'finished_goods', 'is_active' => true,
            ]);
            foreach ($data['checkpoints'] ?? [] as $i => $cp) {
                QualityCheckpoint::create([
                    'tenant_id' => $tenant->id, 'quality_template_id' => $template->id,
                    'name' => $cp['name'], 'specification' => $cp['specification'] ?? null,
                    'sort_order' => $i, 'is_required' => $cp['is_required'] ?? true,
                ]);
            }
            AuditService::log('manufacturing.qc_template_created', $tenant->id, $actor, QualityTemplate::class, $template->id, null, ['name' => $template->name]);

            return $template->fresh('checkpoints');
        });
    }

    public function createInspection(Tenant $tenant, User $actor, ProductionOrder $order, array $data): QualityInspection
    {
        $this->guard($tenant, $actor);
        $this->manufacturing->requirePermission($actor, 'manufacturing.quality.manage');
        if ((int) $order->tenant_id !== (int) $tenant->id) {
            throw new AuthorizationException('Record belongs to another tenant.');
        }
        $template = ! empty($data['quality_template_id'])
            ? QualityTemplate::where('tenant_id', $tenant->id)->findOrFail((int) $data['quality_template_id']) : null;

        return DB::transaction(function () use ($tenant, $actor, $order, $data, $template): QualityInspection {
            $inspection = QualityInspection::create([
                'tenant_id' => $tenant->id, 'production_order_id' => $order->id,
                'production_completion_id' => $data['production_completion_id'] ?? null,
                'quality_template_id' => $template?->id,
                'stage' => $data['stage'] ?? $template?->stage ?? 'finished_goods',
                'status' => QualityInspection::PENDING, 'inspector_id' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);
            AuditService::log('manufacturing.qc_inspection_created', $tenant->id, $actor, QualityInspection::class, $inspection->id, null, ['order_id' => $order->id]);

            return $inspection;
        });
    }

    /** Record checkpoint results and finalize the inspection. A pass releases a quarantined FG batch; a fail quarantines it. */
    public function recordInspection(Tenant $tenant, User $actor, QualityInspection $inspection, array $data): QualityInspection
    {
        $this->guard($tenant, $actor);
        $this->manufacturing->requirePermission($actor, 'manufacturing.quality.manage');
        if ((int) $inspection->tenant_id !== (int) $tenant->id) {
            throw new AuthorizationException('Record belongs to another tenant.');
        }
        if ($inspection->status !== QualityInspection::PENDING) {
            throw ValidationException::withMessages(['inspection' => 'Only a pending inspection can be recorded.']);
        }
        $status = $data['status'] ?? QualityInspection::PASSED;
        if (! in_array($status, [QualityInspection::PASSED, QualityInspection::FAILED, QualityInspection::CONDITIONAL, QualityInspection::REWORK], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid inspection status.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $inspection, $data, $status): QualityInspection {
            $locked = QualityInspection::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($inspection->id);
            $results = $data['results'] ?? [];
            $allRequiredPassed = true;
            foreach ($results as $result) {
                $checkpoint = ! empty($result['quality_checkpoint_id'])
                    ? QualityCheckpoint::where('tenant_id', $tenant->id)->find($result['quality_checkpoint_id']) : null;
                $passed = (bool) ($result['passed'] ?? false);
                if ($checkpoint?->is_required && ! $passed) {
                    $allRequiredPassed = false;
                }
                InspectionResult::create([
                    'tenant_id' => $tenant->id, 'quality_inspection_id' => $locked->id,
                    'quality_checkpoint_id' => $checkpoint?->id,
                    'checkpoint_name' => $checkpoint?->name ?? ($result['checkpoint_name'] ?? 'Checkpoint'),
                    'result_value' => $result['result_value'] ?? null, 'passed' => $passed,
                ]);
            }
            if ($status === QualityInspection::PASSED && ! $allRequiredPassed && $results !== []) {
                throw ValidationException::withMessages(['results' => 'A required checkpoint failed; the inspection cannot pass.']);
            }
            $locked->update(['status' => $status, 'inspected_at' => now(), 'notes' => $data['notes'] ?? $locked->notes]);
            $this->applyBatchHold($tenant, $actor, $locked);
            AuditService::log('manufacturing.qc_inspection_recorded', $tenant->id, $actor, QualityInspection::class, $locked->id, ['status' => QualityInspection::PENDING], ['status' => $status]);

            return $locked->fresh('results');
        });
    }

    private function applyBatchHold(Tenant $tenant, User $actor, QualityInspection $inspection): void
    {
        $completion = $inspection->production_completion_id
            ? ProductionCompletion::where('tenant_id', $tenant->id)->find($inspection->production_completion_id)
            : ProductionCompletion::where('tenant_id', $tenant->id)->where('production_order_id', $inspection->production_order_id)->orderByDesc('id')->first();
        if (! $completion || ! $completion->batch_id) {
            return;
        }
        $batch = Batch::where('tenant_id', $tenant->id)->find($completion->batch_id);
        if (! $batch) {
            return;
        }
        if ($inspection->status === QualityInspection::PASSED && $batch->status === Batch::QUARANTINED) {
            $batch->update(['status' => Batch::ACTIVE, 'released_by' => $actor->id, 'released_at' => now()]);
            AuditService::log('manufacturing.qc_batch_released', $tenant->id, $actor, Batch::class, $batch->id, ['status' => Batch::QUARANTINED], ['status' => Batch::ACTIVE]);
        } elseif (in_array($inspection->status, [QualityInspection::FAILED, QualityInspection::CONDITIONAL, QualityInspection::REWORK], true) && $batch->status === Batch::ACTIVE) {
            $batch->update(['status' => Batch::QUARANTINED, 'quarantined_by' => $actor->id, 'quarantined_at' => now(), 'quarantine_reason' => 'QC '.$inspection->status]);
            AuditService::log('manufacturing.qc_batch_quarantined', $tenant->id, $actor, Batch::class, $batch->id, ['status' => Batch::ACTIVE], ['status' => Batch::QUARANTINED]);
        }
    }

    // ------------------------------------------------------------------
    // Rework
    // ------------------------------------------------------------------

    public function createReworkOrder(Tenant $tenant, User $actor, ProductionOrder $order, array $data): ReworkOrder
    {
        $this->guard($tenant, $actor);
        $this->manufacturing->requirePermission($actor, 'manufacturing.quality.manage');
        if ((int) $order->tenant_id !== (int) $tenant->id) {
            throw new AuthorizationException('Record belongs to another tenant.');
        }
        $completion = ! empty($data['production_completion_id'])
            ? ProductionCompletion::where('tenant_id', $tenant->id)->findOrFail((int) $data['production_completion_id']) : null;
        $qty = (float) $data['quantity'];
        if ($qty <= 0 || ($completion && $qty > (float) $completion->quantity_rejected + 0.0001)) {
            throw ValidationException::withMessages(['quantity' => 'Rework quantity cannot exceed the rejected quantity of the completion.']);
        }
        if ($completion) {
            // Cumulative cap across every non-cancelled rework order for
            // this completion: recovery can never exceed what was rejected.
            $already = ReworkOrder::where('tenant_id', $tenant->id)->where('production_completion_id', $completion->id)->where('status', '!=', ReworkOrder::CANCELLED)->sum('quantity');
            if ((float) $already + $qty > (float) $completion->quantity_rejected + 0.0001) {
                throw ValidationException::withMessages(['quantity' => 'Rework quantity would exceed the rejected quantity remaining for this completion.']);
            }
        }

        return DB::transaction(function () use ($tenant, $actor, $order, $data, $completion, $qty): ReworkOrder {
            $rework = ReworkOrder::create([
                'tenant_id' => $tenant->id, 'reference' => 'RW-'.str_pad((string) ((ReworkOrder::where('tenant_id', $tenant->id)->lockForUpdate()->max('id') ?? 0) + 1), 6, '0', STR_PAD_LEFT),
                'production_order_id' => $order->id, 'production_completion_id' => $completion?->id,
                'quantity' => $qty, 'reason' => $data['reason'] ?? null, 'status' => ReworkOrder::DRAFT,
                'notes' => $data['notes'] ?? null, 'created_by' => $actor->id,
            ]);
            AuditService::log('manufacturing.rework_created', $tenant->id, $actor, ReworkOrder::class, $rework->id, null, ['quantity' => $qty]);

            return $rework;
        });
    }

    public function transitionRework(Tenant $tenant, User $actor, ReworkOrder $rework, string $action): ReworkOrder
    {
        $this->guard($tenant, $actor);
        $this->manufacturing->requirePermission($actor, 'manufacturing.quality.manage');
        if ((int) $rework->tenant_id !== (int) $tenant->id) {
            throw new AuthorizationException('Record belongs to another tenant.');
        }

        return DB::transaction(function () use ($tenant, $actor, $rework, $action): ReworkOrder {
            $from = $rework->status;
            if ($action === 'start' && $from === ReworkOrder::DRAFT) {
                $rework->update(['status' => ReworkOrder::IN_PROGRESS]);
            } elseif ($action === 'cancel' && in_array($from, [ReworkOrder::DRAFT, ReworkOrder::IN_PROGRESS], true)) {
                $rework->update(['status' => ReworkOrder::CANCELLED]);
            } else {
                throw ValidationException::withMessages(['rework' => "Cannot {$action} a rework order in status {$from}."]);
            }
            AuditService::log('manufacturing.rework_'.$action, $tenant->id, $actor, ReworkOrder::class, $rework->id, ['status' => $from], ['status' => $rework->status]);

            return $rework->fresh();
        });
    }

    /**
     * Complete rework: recovered quantity re-enters finished-goods
     * stock at the scrap value already charged to the scrap account,
     * credited back from Scrap & Wastage Loss (a recovery, not new
     * WIP). Idempotent by key; never exceeds the rejected quantity.
     */
    public function completeRework(Tenant $tenant, User $actor, ReworkOrder $rework, ?string $idempotencyKey = null): ProductionCompletion
    {
        $this->guard($tenant, $actor);
        $this->manufacturing->requirePermission($actor, 'manufacturing.quality.manage');
        if ((int) $rework->tenant_id !== (int) $tenant->id) {
            throw new AuthorizationException('Record belongs to another tenant.');
        }
        if ($idempotencyKey) {
            $existing = ProductionCompletion::where('tenant_id', $tenant->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($tenant, $actor, $rework, $idempotencyKey): ProductionCompletion {
            $locked = ReworkOrder::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($rework->id);
            // Replay re-check inside the transaction, after the row lock:
            // the pre-transaction check can miss a concurrent recovery
            // that had not committed yet. The loser returns the winner's
            // recovery instead of failing the status gate below.
            if ($idempotencyKey) {
                $replay = ProductionCompletion::where('tenant_id', $tenant->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($replay) {
                    return $replay;
                }
            }
            if ($locked->status !== ReworkOrder::IN_PROGRESS) {
                throw ValidationException::withMessages(['rework' => 'Only an in-progress rework order can be completed.']);
            }
            $order = ProductionOrder::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($locked->production_order_id);
            $completion = $locked->production_completion_id
                ? ProductionCompletion::where('tenant_id', $tenant->id)->findOrFail($locked->production_completion_id) : null;
            if ($completion) {
                // Authoritative cumulative cap: completed recoveries plus
                // this one may never exceed the rejected quantity.
                $recovered = ReworkOrder::where('tenant_id', $tenant->id)->where('production_completion_id', $completion->id)->where('status', ReworkOrder::COMPLETED)->where('id', '!=', $locked->id)->sum('quantity');
                if ((float) $recovered + (float) $locked->quantity > (float) $completion->quantity_rejected + 0.0001) {
                    throw ValidationException::withMessages(['quantity' => 'Recovered quantity would exceed the rejected quantity of the original completion.']);
                }
            }
            $scrap = $completion
                ? ScrapRecord::where('tenant_id', $tenant->id)->where('production_completion_id', $completion->id)->first() : null;
            $scrapUnit = ($scrap && (float) $scrap->quantity > 0) ? bcdiv((string) $scrap->cost_amount, number_format((float) $scrap->quantity, 4, '.', ''), 4) : '0';
            $value = bcmul($scrapUnit, number_format((float) $locked->quantity, 4, '.', ''), 2);
            $recovered = ProductionCompletion::create([
                'tenant_id' => $tenant->id, 'production_order_id' => $order->id,
                'quantity_good' => (float) $locked->quantity, 'quantity_rejected' => 0, 'quantity_damaged' => 0,
                'batch_number' => $completion?->batch_number,
                'unit_cost' => $scrapUnit, 'total_cost' => $value, 'qc_status' => QualityInspection::PENDING,
                'is_recovery' => true,
                'idempotency_key' => $idempotencyKey, 'completed_by' => $actor->id, 'completed_at' => now(),
            ]);
            $product = $order->product;
            $reworkLine = [
                'product_id' => $product->id, 'variant_id' => 0, 'quantity' => (float) $locked->quantity,
                'unit_cost' => (float) $scrapUnit,
                'reason' => 'Reworked goods '.$order->reference,
            ];
            if ($product->track_batch) {
                $reworkLine['batch_number'] = $completion?->batch_number;
                $reworkLine['batch_status'] = Batch::QUARANTINED;
            }
            $movements = $this->inventory->stockIn($tenant, $actor, [
                'branch_id' => $order->branch_id, 'warehouse_id' => $order->warehouse_id,
                'movement_type' => StockMovement::PRODUCTION_IN,
                'reference_type' => ProductionCompletion::class, 'reference_id' => $recovered->id,
                'idempotency_key' => $idempotencyKey ? $idempotencyKey.':stock' : null,
                'lines' => [$reworkLine],
            ]);
            $movement = $movements[0] ?? null;
            if ($movement) {
                $recovered->update(['batch_id' => $movement->batch_id]);
            }
            $this->posting->postReworkRecovery($recovered, $value, $actor);
            $journal = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', ProductionCompletion::class)->where('source_id', $recovered->id)->where('status', JournalEntry::POSTED)->first();
            $recovered->update(['journal_entry_id' => $journal?->id]);
            $order->update([
                'produced_quantity' => bcadd((string) $order->produced_quantity, number_format((float) $locked->quantity, 4, '.', ''), 4),
                'status' => bccomp(number_format((float) $order->produced_quantity + (float) $locked->quantity, 4, '.', ''), number_format((float) $order->planned_quantity, 4, '.', ''), 4) >= 0 ? ProductionOrder::COMPLETED : $order->status,
                'actual_finish' => bccomp(number_format((float) $order->produced_quantity + (float) $locked->quantity, 4, '.', ''), number_format((float) $order->planned_quantity, 4, '.', ''), 4) >= 0 ? now() : $order->actual_finish,
            ]);
            $locked->update(['status' => ReworkOrder::COMPLETED, 'completed_at' => now()]);
            AuditService::log('manufacturing.rework_completed', $tenant->id, $actor, ReworkOrder::class, $locked->id, ['status' => ReworkOrder::IN_PROGRESS], ['status' => ReworkOrder::COMPLETED, 'recovered' => (float) $locked->quantity]);

            return $recovered->fresh();
        });
    }

    // ------------------------------------------------------------------
    // Scrap (order-linked, through the ledger)
    // ------------------------------------------------------------------

    public function recordScrap(Tenant $tenant, User $actor, ProductionOrder $order, array $data): ScrapRecord
    {
        $this->guard($tenant, $actor);
        $this->manufacturing->requirePermission($actor, 'manufacturing.quality.manage');
        if ((int) $order->tenant_id !== (int) $tenant->id) {
            throw new AuthorizationException('Record belongs to another tenant.');
        }
        $product = \App\Models\Product::where('tenant_id', $tenant->id)->findOrFail((int) $data['product_id']);
        $qty = (float) $data['quantity'];
        if ($qty <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Scrap quantity must be greater than zero.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $order, $product, $qty, $data): ScrapRecord {
            $movements = $this->inventory->stockOut($tenant, $actor, [
                'branch_id' => $order->branch_id, 'warehouse_id' => $order->warehouse_id,
                'movement_type' => StockMovement::DAMAGE_OUT,
                'reference_type' => ProductionOrder::class, 'reference_id' => $order->id,
                'allow_negative_stock' => false,
                'lines' => [['product_id' => $product->id, 'variant_id' => 0, 'quantity' => $qty, 'batch_id' => $data['batch_id'] ?? null, 'reason' => 'Scrap: '.($data['reason'] ?? 'damaged material')]],
            ]);
            $cost = '0';
            foreach ($movements as $movement) {
                $cost = bcadd($cost, (string) $movement->total_cost, 2);
            }
            $scrap = ScrapRecord::create([
                'tenant_id' => $tenant->id, 'production_order_id' => $order->id,
                'production_completion_id' => $data['production_completion_id'] ?? null,
                'product_id' => $product->id, 'quantity' => $qty,
                'reason' => $data['reason'] ?? 'Damaged material', 'cost_amount' => $cost,
                'recorded_by' => $actor->id, 'recorded_at' => now(),
            ]);
            // Completion-linked scrap left WIP (rejected output); standalone
            // warehouse scrap never entered WIP and credits Inventory.
            if ($scrap->production_completion_id) {
                $this->posting->postScrap($scrap, $actor);
            } else {
                $this->posting->postInventoryScrap($scrap, $actor);
            }
            $journal = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', ScrapRecord::class)->where('source_id', $scrap->id)->where('status', JournalEntry::POSTED)->first();
            $scrap->update(['journal_entry_id' => $journal?->id]);
            AuditService::log('manufacturing.scrap_recorded', $tenant->id, $actor, ScrapRecord::class, $scrap->id, null, ['quantity' => $qty, 'cost' => $cost]);

            return $scrap->fresh();
        });
    }
}
