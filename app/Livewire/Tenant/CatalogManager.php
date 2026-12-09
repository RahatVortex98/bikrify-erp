<?php

namespace App\Livewire\Tenant;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Tenant;
use App\Models\Unit;
use App\Services\CatalogService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class CatalogManager extends Component
{
    public string $tab = 'categories';
    public ?int $editingId = null;
    public ?string $message = null;

    // Category form
    public string $catName = '';
    public ?int $catParentId = null;
    public ?string $catDescription = null;
    public bool $catActive = true;
    public int $catSort = 0;

    // Brand form
    public string $brandName = '';
    public ?string $brandDescription = null;
    public bool $brandActive = true;

    // Unit form
    public string $unitName = '';
    public string $unitSymbol = '';
    public ?int $unitBaseId = null;
    public string $unitFactor = '1';
    public bool $unitActive = true;

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['categories', 'brands', 'units'], true) ? $tab : 'categories';
        $this->resetForm();
    }

    public function saveCategory(CatalogService $service): void
    {
        $tenant = $this->tenant();
        $this->validate(['catName' => ['required', 'string', 'max:255']]);
        try {
            if ($this->editingId) {
                $category = Category::where('tenant_id', $tenant->id)->findOrFail($this->editingId);
                $service->updateCategory($category, auth()->user(), [
                    'name' => $this->catName, 'parent_id' => $this->catParentId,
                    'description' => $this->catDescription, 'is_active' => $this->catActive, 'sort_order' => $this->catSort,
                ]);
                $this->message = 'Category updated.';
            } else {
                $service->createCategory($tenant, auth()->user(), [
                    'name' => $this->catName, 'parent_id' => $this->catParentId,
                    'description' => $this->catDescription, 'is_active' => $this->catActive, 'sort_order' => $this->catSort,
                ]);
                $this->message = 'Category created.';
            }
        } catch (ValidationException $e) {
            $this->addError('form', $e->getMessage());
            return;
        }
        $this->resetForm();
    }

    public function editCategory(int $id): void
    {
        $tenant = $this->tenant();
        $category = Category::where('tenant_id', $tenant->id)->findOrFail($id);
        $this->tab = 'categories';
        $this->editingId = $category->id;
        $this->catName = $category->name;
        $this->catParentId = $category->parent_id;
        $this->catDescription = $category->description;
        $this->catActive = $category->is_active;
        $this->catSort = $category->sort_order;
    }

    public function deleteCategory(int $id, CatalogService $service): void
    {
        $tenant = $this->tenant();
        $category = Category::where('tenant_id', $tenant->id)->findOrFail($id);
        try {
            $service->deleteCategory($category, auth()->user());
            $this->message = 'Category deleted.';
        } catch (ValidationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function saveBrand(CatalogService $service): void
    {
        $tenant = $this->tenant();
        $this->validate(['brandName' => ['required', 'string', 'max:255']]);
        $service->createBrand($tenant, auth()->user(), [
            'name' => $this->brandName, 'description' => $this->brandDescription, 'is_active' => $this->brandActive,
        ]);
        $this->message = 'Brand created.';
        $this->resetForm();
    }

    public function deleteBrand(int $id, CatalogService $service): void
    {
        $tenant = $this->tenant();
        $brand = Brand::where('tenant_id', $tenant->id)->findOrFail($id);
        try {
            $service->deleteBrand($brand, auth()->user());
            $this->message = 'Brand deleted.';
        } catch (ValidationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function saveUnit(CatalogService $service): void
    {
        $tenant = $this->tenant();
        $this->validate([
            'unitName' => ['required', 'string', 'max:255'],
            'unitSymbol' => ['required', 'string', 'max:20'],
            'unitFactor' => ['required', 'numeric', 'gt:0'],
        ]);
        try {
            $service->createUnit($tenant, auth()->user(), [
                'name' => $this->unitName, 'symbol' => $this->unitSymbol,
                'base_unit_id' => $this->unitBaseId, 'conversion_factor' => $this->unitFactor,
                'is_active' => $this->unitActive,
            ]);
            $this->message = 'Unit created.';
        } catch (ValidationException $e) {
            $this->addError('form', $e->getMessage());
            return;
        }
        $this->resetForm();
    }

    public function deleteUnit(int $id, CatalogService $service): void
    {
        $tenant = $this->tenant();
        $unit = Unit::where('tenant_id', $tenant->id)->findOrFail($id);
        try {
            $service->deleteUnit($unit, auth()->user());
            $this->message = 'Unit deleted.';
        } catch (ValidationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function resetForm(): void
    {
        $this->editingId = null;
        $this->catName = '';
        $this->catParentId = null;
        $this->catDescription = null;
        $this->catActive = true;
        $this->catSort = 0;
        $this->brandName = '';
        $this->brandDescription = null;
        $this->brandActive = true;
        $this->unitName = '';
        $this->unitSymbol = '';
        $this->unitBaseId = null;
        $this->unitFactor = '1';
        $this->unitActive = true;
        $this->resetErrorBag();
    }

    public function render()
    {
        $tenant = $this->tenant();

        return view('livewire.tenant.catalog-manager', [
            'categories' => Category::where('tenant_id', $tenant->id)->with('parent')->orderBy('sort_order')->orderBy('name')->get(),
            'brands' => Brand::where('tenant_id', $tenant->id)->orderBy('name')->get(),
            'units' => Unit::where('tenant_id', $tenant->id)->with('baseUnit')->orderBy('name')->get(),
        ]);
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');

        return $tenant;
    }
}
