<?php
namespace App\Livewire\Tenant;
use App\Models\Prescription;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Services\PharmacyDispensingService;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class DispensingManager extends Component
{
    public ?string $message = null;
    public ?int $prescriptionId = null;
    public ?int $warehouseId = null;
    public array $quantities = [];
    public array $batchIds = [];
    public string $paymentMethod = 'cash';
    public float $paymentAmount = 0;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function selectPrescription(int $id): void
    {
        $rx = Prescription::where('tenant_id', $this->tenant()->id)->with('items.product')->findOrFail($id);
        $this->prescriptionId = $rx->id;
        $this->quantities = [];
        $this->batchIds = [];
        foreach ($rx->items as $item) {
            $this->quantities[$item->id] = (float) $item->remaining();
            $this->batchIds[$item->id] = 0;
        }
        $this->paymentAmount = (float) $rx->items->sum(fn ($i) => (float) $i->product->selling_price * (float) $i->remaining());
    }
    public function dispense(PharmacyDispensingService $service): void
    {
        try {
            $rx = Prescription::where('tenant_id', $this->tenant()->id)->findOrFail($this->prescriptionId);
            $lines = [];
            foreach ($this->quantities as $itemId => $qty) {
                if ((float) $qty > 0) {
                    $lines[] = ['prescription_item_id' => (int) $itemId, 'quantity' => (float) $qty, 'batch_id' => (int) ($this->batchIds[$itemId] ?? 0)];
                }
            }
            $sale = $service->dispense($this->tenant(), auth()->user(), $rx, [
                'branch_id' => $rx->branch_id, 'warehouse_id' => $this->warehouseId,
                'lines' => $lines,
                'payments' => [['payment_method' => $this->paymentMethod, 'amount' => $this->paymentAmount]],
            ]);
            $this->message = 'Dispensed. Invoice '.$sale->invoice_no.' ('.number_format((float) $sale->grand_total, 2).' BDT).';
            $this->prescriptionId = null;
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(PharmacyService $service)
    {
        $prescription = $this->prescriptionId ? Prescription::where('tenant_id', $this->tenant()->id)->with(['items.product.batches'])->find($this->prescriptionId) : null;
        return view('livewire.tenant.dispensing-manager', [
            'prescriptions' => $service->prescriptionsQuery($this->tenant(), auth()->user())->whereIn('status', Prescription::DISPENSABLE)->paginate(10),
            'prescription' => $prescription,
            'warehouses' => Warehouse::where('tenant_id', $this->tenant()->id)->orderBy('name')->get(),
        ]);
    }
}
