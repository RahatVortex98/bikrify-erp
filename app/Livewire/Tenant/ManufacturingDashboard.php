<?php
namespace App\Livewire\Tenant;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\QualityInspection;
use App\Services\ManufacturingService;
class ManufacturingDashboard extends Component
{
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function render(ManufacturingService $service)
    {
        $t = $this->tenant(); $u = auth()->user();
        $orders = $service->ordersQuery($t, $u);
        $open = (clone $orders)->whereIn('status', [ProductionOrder::RELEASED, ProductionOrder::IN_PROGRESS, ProductionOrder::PARTIALLY_COMPLETED])->count();
        $wip = '0';
        foreach ((clone $orders)->whereIn('status', [ProductionOrder::RELEASED, ProductionOrder::IN_PROGRESS, ProductionOrder::PARTIALLY_COMPLETED])->get() as $o) { $wip = bcadd($wip, $service->remainingWipCost($o), 2); }
        return view('livewire.tenant.manufacturing-dashboard', [
            'openOrders' => $open,
            'completedOrders' => (clone $orders)->where('status', ProductionOrder::COMPLETED)->count(),
            'plans' => $service->plansQuery($t, $u)->whereIn('status', [ProductionPlan::DRAFT, ProductionPlan::SUBMITTED, ProductionPlan::APPROVED])->count(),
            'pendingQc' => QualityInspection::where('tenant_id', $t->id)->where('status', QualityInspection::PENDING)->count(),
            'wip' => $wip,
            'recentOrders' => (clone $orders)->orderByDesc('id')->limit(8)->get(),
        ]);
    }
}
