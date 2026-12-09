<?php
namespace App\Livewire\Tenant;
use App\Models\Batch;
use App\Models\BatchRecall;
use App\Models\Prescription;
use App\Models\Tenant;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Livewire\Component;
class PharmacyDashboard extends Component
{
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function render(PharmacyService $service)
    {
        $t = $this->tenant();
        $expiry = $service->expiryReport($t, auth()->user());
        $blocked = $service->blockedStockReport($t, auth()->user());
        return view('livewire.tenant.pharmacy-dashboard', [
            'verifiedCount' => Prescription::where('tenant_id', $t->id)->whereIn('status', Prescription::DISPENSABLE)->count(),
            'partialCount' => Prescription::where('tenant_id', $t->id)->where('status', Prescription::PARTIALLY_DISPENSED)->count(),
            'nearExpiry' => count($expiry['near_expiry']),
            'expired' => count($expiry['expired']),
            'quarantined' => count($blocked['quarantined']),
            'recalled' => count($blocked['recalled']),
            'activeRecalls' => BatchRecall::where('tenant_id', $t->id)->where('status', BatchRecall::ACTIVE)->count(),
            'recentPrescriptions' => Prescription::where('tenant_id', $t->id)->orderByDesc('id')->limit(5)->get(),
            'recentRecalls' => BatchRecall::where('tenant_id', $t->id)->orderByDesc('id')->limit(5)->get(),
        ]);
    }
}
