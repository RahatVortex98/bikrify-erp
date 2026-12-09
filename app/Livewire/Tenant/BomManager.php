<?php
namespace App\Livewire\Tenant;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

use App\Models\Bom;
use App\Models\Product;
use App\Services\ManufacturingService;
class BomManager extends Component
{
    public ?string $message = null;
    public ?int $productId = null;
    public float $productionQuantity = 1;
    public string $description = '';
    public array $lines = [['product_id' => null, 'quantity' => 1, 'wastage_percent' => 0, 'substitute_product_id' => null]];
    public string $statusFilter = '';
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function addLine(): void { $this->lines[] = ['product_id' => null, 'quantity' => 1, 'wastage_percent' => 0, 'substitute_product_id' => null]; }
    public function create(ManufacturingService $service): void
    {
        try {
            $service->createBom($this->tenant(), auth()->user(), ['product_id' => $this->productId, 'production_quantity' => $this->productionQuantity, 'description' => $this->description ?: null, 'lines' => array_values(array_filter($this->lines, fn ($l) => ! empty($l['product_id'])))]);
            $this->message = 'Bill of materials created as a draft.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function transition(int $id, string $action, ManufacturingService $service): void
    {
        try { $service->transitionBom($this->tenant(), auth()->user(), Bom::where('tenant_id', $this->tenant()->id)->findOrFail($id), $action); $this->message = 'BOM '.$action.'.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function newVersion(int $id, ManufacturingService $service): void
    {
        try { $service->copyBomAsNewVersion($this->tenant(), auth()->user(), Bom::where('tenant_id', $this->tenant()->id)->findOrFail($id)); $this->message = 'New BOM version drafted.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render()
    {
        $q = Bom::where('tenant_id', $this->tenant()->id)->with(['product', 'lines.product']);
        if ($this->statusFilter) { $q->where('status', $this->statusFilter); }
        return view('livewire.tenant.bom-manager', ['boms' => $q->orderByDesc('id')->paginate(10), 'products' => Product::where('tenant_id', $this->tenant()->id)->orderBy('name')->get()]);
    }
}
