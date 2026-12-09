<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Categories, brands and units. All lookups are tenant-scoped; deletes are
 * blocked while records are referenced, never cascaded silently.
 */
final class CatalogService
{
    public function createCategory(Tenant $tenant, User $actor, array $data): Category
    {
        return DB::transaction(function () use ($tenant, $actor, $data) {
            $parent = null;
            if (! empty($data['parent_id'])) {
                $parent = Category::where('tenant_id', $tenant->id)->findOrFail($data['parent_id']);
            }

            $category = Category::create([
                'tenant_id' => $tenant->id,
                'parent_id' => $parent?->id,
                'name' => $data['name'],
                'slug' => $this->uniqueSlug(Category::class, $tenant->id, $data['name']),
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'sort_order' => $data['sort_order'] ?? 0,
            ]);

            AuditService::log('catalog.category_created', $tenant->id, $actor, Category::class, $category->id, null, ['name' => $category->name]);

            return $category;
        });
    }

    public function updateCategory(Category $category, User $actor, array $data): Category
    {
        $before = $category->only(['name', 'parent_id', 'is_active']);
        $category->update([
            'name' => $data['name'] ?? $category->name,
            'parent_id' => array_key_exists('parent_id', $data) ? $data['parent_id'] : $category->parent_id,
            'description' => $data['description'] ?? $category->description,
            'is_active' => $data['is_active'] ?? $category->is_active,
            'sort_order' => $data['sort_order'] ?? $category->sort_order,
        ]);
        AuditService::log('catalog.category_updated', $category->tenant_id, $actor, Category::class, $category->id, $before, $category->only(['name', 'parent_id', 'is_active']));

        return $category;
    }

    /** @throws ValidationException */
    public function deleteCategory(Category $category, User $actor): void
    {
        if ($category->children()->exists() || $category->products()->exists()) {
            throw ValidationException::withMessages(['category' => 'This category is in use by subcategories or products and cannot be deleted. Deactivate it instead.']);
        }
        $name = $category->name;
        $category->delete();
        AuditService::log('catalog.category_deleted', $category->tenant_id, $actor, Category::class, $category->id, ['name' => $name]);
    }

    public function createBrand(Tenant $tenant, User $actor, array $data): Brand
    {
        return DB::transaction(function () use ($tenant, $actor, $data) {
            $brand = Brand::create([
                'tenant_id' => $tenant->id,
                'name' => $data['name'],
                'slug' => $this->uniqueSlug(Brand::class, $tenant->id, $data['name']),
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);
            AuditService::log('catalog.brand_created', $tenant->id, $actor, Brand::class, $brand->id, null, ['name' => $brand->name]);

            return $brand;
        });
    }

    /** @throws ValidationException */
    public function deleteBrand(Brand $brand, User $actor): void
    {
        if ($brand->products()->exists()) {
            throw ValidationException::withMessages(['brand' => 'This brand is assigned to products and cannot be deleted. Deactivate it instead.']);
        }
        $brand->delete();
        AuditService::log('catalog.brand_deleted', $brand->tenant_id, $actor, Brand::class, $brand->id, ['name' => $brand->name]);
    }

    public function createUnit(Tenant $tenant, User $actor, array $data): Unit
    {
        return DB::transaction(function () use ($tenant, $actor, $data) {
            $base = null;
            if (! empty($data['base_unit_id'])) {
                $base = Unit::where('tenant_id', $tenant->id)->findOrFail($data['base_unit_id']);
            }
            $factor = (float) ($data['conversion_factor'] ?? 1);
            if ($factor <= 0) {
                throw ValidationException::withMessages(['conversion_factor' => 'Conversion factor must be greater than zero.']);
            }

            $unit = Unit::create([
                'tenant_id' => $tenant->id,
                'name' => $data['name'],
                'symbol' => $data['symbol'],
                'base_unit_id' => $base?->id,
                'conversion_factor' => $factor,
                'is_active' => $data['is_active'] ?? true,
            ]);
            AuditService::log('catalog.unit_created', $tenant->id, $actor, Unit::class, $unit->id, null, ['name' => $unit->name]);

            return $unit;
        });
    }

    /** @throws ValidationException */
    public function deleteUnit(Unit $unit, User $actor): void
    {
        $inUse = \App\Models\Product::where('tenant_id', $unit->tenant_id)->where('unit_id', $unit->id)->exists()
            || Unit::where('tenant_id', $unit->tenant_id)->where('base_unit_id', $unit->id)->exists();
        if ($inUse) {
            throw ValidationException::withMessages(['unit' => 'This unit is in use and cannot be deleted. Deactivate it instead.']);
        }
        $unit->delete();
        AuditService::log('catalog.unit_deleted', $unit->tenant_id, $actor, Unit::class, $unit->id, ['name' => $unit->name]);
    }

    private function uniqueSlug(string $model, int $tenantId, string $name): string
    {
        $base = Str::slug($name) ?: 'item';
        $slug = $base;
        $i = 2;
        while ($model::where('tenant_id', $tenantId)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
