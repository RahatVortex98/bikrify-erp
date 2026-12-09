<?php

namespace App\Services;

use App\Models\Bom;
use App\Models\MaterialIssue;
use App\Models\ProductionCompletion;
use App\Models\ProductionCost;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\QualityInspection;
use App\Models\ReworkOrder;
use App\Models\ScrapRecord;
use App\Models\StockBalance;
use App\Models\Tenant;
use App\Models\User;

/** Branch-scoped manufacturing reporting. All figures come from the ledger, orders, costs and QC records — never hardcoded. */
class ManufacturingReportService
{
    public function __construct(private ManufacturingService $manufacturing) {}

    private function scope(Tenant $tenant, User $actor, string $model)
    {
        $query = $model::where('tenant_id', $tenant->id);
        if (! $actor->canManageTenant()) {
            $query->whereIn('branch_id', $actor->accessibleBranchIds());
        }

        return $query;
    }

    public function bomReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->manufacturing->requireProduction($tenant, $actor);
        $query = Bom::where('tenant_id', $tenant->id)->with(['product', 'lines']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $query->whereHas('product', fn ($q) => $q->where('name', 'like', '%'.$filters['search'].'%'));
        }
        $rows = $query->orderByDesc('id')->get()->map(fn (Bom $b) => [
            'reference' => $b->reference, 'product' => $b->product->name, 'version' => $b->version,
            'status' => $b->status, 'lines' => $b->lines->count(),
            'production_quantity' => (float) $b->production_quantity,
        ])->all();

        return ['rows' => $rows, 'count' => count($rows)];
    }

    public function planReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $query = $this->scope($tenant, $actor, ProductionPlan::class)->with('product');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $rows = $query->orderByDesc('id')->get()->map(fn (ProductionPlan $p) => [
            'reference' => $p->reference, 'product' => $p->product->name,
            'planned_quantity' => (float) $p->planned_quantity, 'required_date' => $p->required_date?->toDateString(),
            'status' => $p->status, 'priority' => $p->priority,
        ])->all();

        return ['rows' => $rows, 'count' => count($rows)];
    }

    public function orderReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $query = $this->scope($tenant, $actor, ProductionOrder::class)->with('product');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        $orders = $query->orderByDesc('id')->get();
        $rows = $orders->map(fn (ProductionOrder $o) => [
            'reference' => $o->reference, 'product' => $o->product->name,
            'planned_quantity' => (float) $o->planned_quantity, 'produced_quantity' => (float) $o->produced_quantity,
            'status' => $o->status, 'bom_version' => $o->bom_snapshot['version'] ?? null,
        ])->all();
        $byStatus = $orders->groupBy('status')->map(fn ($g) => $g->count())->all();

        return ['rows' => $rows, 'count' => count($rows), 'by_status' => $byStatus];
    }

    public function consumptionReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $query = $this->manufacturing->issuesQuery($tenant, $actor)->with(['product', 'order']);
        if (! empty($filters['kind'])) {
            $query->where('kind', $filters['kind']);
        }
        $issues = $query->orderByDesc('id')->get();
        $rows = $issues->map(fn (MaterialIssue $i) => [
            'reference' => $i->reference, 'order' => $i->order->reference, 'product' => $i->product->name,
            'kind' => $i->kind, 'quantity' => (float) $i->quantity, 'issue_date' => $i->issue_date->toDateString(),
        ])->all();
        $totals = [];
        foreach ($issues as $issue) {
            $key = $issue->product->name;
            $totals[$key] = ($totals[$key] ?? 0) + ($issue->kind === MaterialIssue::RETURN ? -1 : 1) * (float) $issue->quantity;
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /** Aggregate shortage across all open orders: MRP requirements minus available stock per product/branch/warehouse. */
    public function shortageReport(Tenant $tenant, User $actor): array
    {
        $orders = $this->scope($tenant, $actor, ProductionOrder::class)
            ->whereIn('status', [ProductionOrder::RELEASED, ProductionOrder::IN_PROGRESS, ProductionOrder::PARTIALLY_COMPLETED])->get();
        $aggregate = [];
        foreach ($orders as $order) {
            $remaining = $this->manufacturing->remainingRequired($order);
            foreach ($remaining as $pid => $qty) {
                $key = $order->branch_id.'|'.$order->warehouse_id.'|'.$pid;
                $aggregate[$key] = ($aggregate[$key] ?? 0) + $qty;
            }
        }
        $rows = [];
        foreach ($aggregate as $key => $required) {
            [$branchId, $warehouseId, $pid] = explode('|', $key);
            $balances = StockBalance::where('tenant_id', $tenant->id)->where('product_id', (int) $pid)->where('branch_id', (int) $branchId)->where('warehouse_id', (int) $warehouseId)->get();
            $available = $balances->sum(fn ($b) => (float) $b->quantity - (float) $b->reserved_quantity);
            $product = \App\Models\Product::find((int) $pid);
            $rows[] = [
                'product' => $product?->name, 'branch_id' => (int) $branchId, 'warehouse_id' => (int) $warehouseId,
                'required' => round($required, 4), 'available' => round($available, 4),
                'shortage' => round(max(0, $required - $available), 4),
            ];
        }

        return ['rows' => $rows];
    }

    public function productionReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $query = $this->manufacturing->completionsQuery($tenant, $actor)->with('order.product');
        $completions = $query->orderByDesc('id')->get();
        $rows = $completions->map(fn (ProductionCompletion $c) => [
            'order' => $c->order->reference, 'product' => $c->order->product->name,
            'good' => (float) $c->quantity_good, 'rejected' => (float) $c->quantity_rejected,
            'damaged' => (float) $c->quantity_damaged, 'unit_cost' => (float) $c->unit_cost,
            'total_cost' => (float) $c->total_cost, 'qc_status' => $c->qc_status,
            'completed_at' => $c->completed_at->toDateString(), 'corrected' => $c->is_corrected,
        ])->all();

        return ['rows' => $rows, 'totals' => [
            'good' => $completions->sum('quantity_good'), 'rejected' => $completions->sum('quantity_rejected'),
            'damaged' => $completions->sum('quantity_damaged'), 'cost' => $completions->sum('total_cost'),
        ]];
    }

    public function costReport(Tenant $tenant, User $actor): array
    {
        $orders = $this->scope($tenant, $actor, ProductionOrder::class)->with('product')->orderByDesc('id')->get();
        $rows = [];
        foreach ($orders as $order) {
            $planned = $this->manufacturing->plannedCost($tenant, $actor, $order);
            $variance = $this->manufacturing->variance($tenant, $actor, $order);
            $rows[] = [
                'reference' => $order->reference, 'product' => $order->product->name,
                'planned_total' => $planned['total'], 'planned_unit' => $planned['unit_cost'],
                'actual_total' => $variance['actual_total'], 'actual_unit' => $variance['actual_unit'],
                'total_variance' => $variance['total_variance'], 'unit_variance' => $variance['unit_variance'],
                'material_usage_variance' => $variance['material_usage_variance'],
                'wip_remaining' => $this->manufacturing->remainingWipCost($order),
            ];
        }

        return ['rows' => $rows];
    }

    public function wastageReport(Tenant $tenant, User $actor): array
    {
        $scraps = ScrapRecord::where('tenant_id', $tenant->id)->with(['product', 'order'])->orderByDesc('id')->get();
        if (! $actor->canManageTenant()) {
            $scraps = $scraps->filter(fn (ScrapRecord $s) => ! $s->order || in_array($s->order->branch_id, $actor->accessibleBranchIds(), true));
        }
        $rows = $scraps->map(fn (ScrapRecord $s) => [
            'order' => $s->order?->reference, 'product' => $s->product->name,
            'quantity' => (float) $s->quantity, 'cost' => (float) $s->cost_amount,
            'reason' => $s->reason, 'recorded_at' => $s->recorded_at->toDateString(),
        ])->all();

        return ['rows' => $rows, 'total_cost' => $scraps->sum('cost_amount')];
    }

    public function qcReport(Tenant $tenant, User $actor): array
    {
        $query = QualityInspection::where('tenant_id', $tenant->id)->with(['order', 'template']);
        if (! $actor->canManageTenant()) {
            $query->whereHas('order', fn ($q) => $q->whereIn('branch_id', $actor->accessibleBranchIds()));
        }
        $inspections = $query->orderByDesc('id')->get();
        $rows = $inspections->map(fn (QualityInspection $i) => [
            'order' => $i->order?->reference, 'stage' => $i->stage, 'status' => $i->status,
            'template' => $i->template?->name, 'inspected_at' => $i->inspected_at?->toDateString(),
        ])->all();

        return ['rows' => $rows, 'by_status' => $inspections->groupBy('status')->map(fn ($g) => $g->count())->all()];
    }

    public function reworkReport(Tenant $tenant, User $actor): array
    {
        $query = ReworkOrder::where('tenant_id', $tenant->id)->with('order');
        if (! $actor->canManageTenant()) {
            $query->whereHas('order', fn ($q) => $q->whereIn('branch_id', $actor->accessibleBranchIds()));
        }
        $rows = $query->orderByDesc('id')->get()->map(fn (ReworkOrder $r) => [
            'reference' => $r->reference, 'order' => $r->order->reference,
            'quantity' => (float) $r->quantity, 'status' => $r->status, 'reason' => $r->reason,
        ])->all();

        return ['rows' => $rows];
    }

    public function branchReport(Tenant $tenant, User $actor): array
    {
        $orders = $this->scope($tenant, $actor, ProductionOrder::class)->with('branch')->get();
        $rows = [];
        foreach ($orders->groupBy('branch_id') as $branchId => $group) {
            $rows[] = [
                'branch' => $group->first()->branch?->name, 'orders' => $group->count(),
                'planned' => $group->sum('planned_quantity'), 'produced' => $group->sum('produced_quantity'),
                'completed' => $group->where('status', ProductionOrder::COMPLETED)->count(),
            ];
        }

        return ['rows' => $rows];
    }

    public function toCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, array_values($row)));
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
