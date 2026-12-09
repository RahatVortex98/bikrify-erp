<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductBundleComponent;
use App\Models\ProductImage;
use App\Models\ProductPriceTier;
use App\Models\ProductVariant;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Product catalog rules: tenant-scoped SKU/barcode uniqueness (products and
 * variants share one namespace per tenant), subscription product limits,
 * variant/bundle/price-tier management and image storage on the private disk.
 */
final class ProductService
{
    public function __construct(private EntitlementService $entitlements) {}

    /** @throws ValidationException */
    public function assertCodeAvailable(Tenant $tenant, ?string $sku, ?string $barcode, ?int $excludeProductId = null, ?int $excludeVariantId = null): void
    {
        foreach (['sku' => $sku, 'barcode' => $barcode] as $field => $value) {
            if ($value === null || trim($value) === '') {
                continue;
            }
            $lower = mb_strtolower(trim($value));

            $productHit = Product::where('tenant_id', $tenant->id)
                ->whereRaw('LOWER('.$field.') = ?', [$lower])
                ->when($excludeProductId, fn ($q) => $q->where('id', '!=', $excludeProductId))
                ->exists();
            $variantHit = ProductVariant::where('tenant_id', $tenant->id)
                ->whereRaw('LOWER('.$field.') = ?', [$lower])
                ->when($excludeVariantId, fn ($q) => $q->where('id', '!=', $excludeVariantId))
                ->exists();

            if ($productHit || $variantHit) {
                throw ValidationException::withMessages([$field => 'This '.strtoupper($field).' is already used by another product or variant in your business.']);
            }
        }
    }

    /** @throws ValidationException */
    public function createProduct(Tenant $tenant, User $actor, array $data): Product
    {
        $limit = $this->entitlements->limit($tenant, 'products');
        $count = Product::where('tenant_id', $tenant->id)->count();
        if ($count >= $limit) {
            throw ValidationException::withMessages(['product' => "Your package allows {$limit} products. Upgrade your package to add more."]);
        }

        $this->assertCodeAvailable($tenant, $data['sku'] ?? null, $data['barcode'] ?? null);

        return DB::transaction(function () use ($tenant, $actor, $data) {
            $product = Product::create($this->productAttributes($tenant, $data));

            if (! empty($data['gallery_paths'])) {
                foreach ($data['gallery_paths'] as $i => $path) {
                    ProductImage::create([
                        'tenant_id' => $tenant->id, 'product_id' => $product->id,
                        'path' => $path, 'sort_order' => $i, 'is_primary' => $i === 0,
                    ]);
                }
            }

            $this->syncPriceTiers($tenant, $product, $data['price_tiers'] ?? []);
            $this->syncBundleComponents($tenant, $product, $data['bundle_components'] ?? []);

            AuditService::log('product.created', $tenant->id, $actor, Product::class, $product->id, null, ['name' => $product->name, 'sku' => $product->sku]);

            return $product;
        });
    }

    /** @throws ValidationException */
    public function updateProduct(Product $product, User $actor, array $data): Product
    {
        $this->assertCodeAvailable($product->tenant, $data['sku'] ?? null, $data['barcode'] ?? null, $product->id);

        return DB::transaction(function () use ($product, $actor, $data) {
            $before = $product->only(['name', 'sku', 'barcode', 'selling_price', 'status']);
            $product->update($this->productAttributes($product->tenant, $data, $product));
            $this->syncPriceTiers($product->tenant, $product, $data['price_tiers'] ?? null);
            $this->syncBundleComponents($product->tenant, $product, $data['bundle_components'] ?? null);
            AuditService::log('product.updated', $product->tenant_id, $actor, Product::class, $product->id, $before, $product->only(['name', 'sku', 'barcode', 'selling_price', 'status']));

            return $product->fresh();
        });
    }

    /** @throws ValidationException */
    public function deleteProduct(Product $product, User $actor): void
    {
        $tenantId = $product->tenant_id;
        $variantIds = $product->variants()->pluck('id')->all();

        $blocked = StockMovement::where('tenant_id', $tenantId)->where('product_id', $product->id)->exists()
            || StockBalance::where('tenant_id', $tenantId)->where('product_id', $product->id)
                ->where(fn ($q) => $q->where('quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))->exists()
            || \App\Models\SerialNumber::where('tenant_id', $tenantId)->where('product_id', $product->id)->exists()
            || ProductBundleComponent::where('tenant_id', $tenantId)->where('component_product_id', $product->id)->exists()
            || \App\Models\StockTransferItem::whereIn('stock_transfer_id', \App\Models\StockTransfer::where('tenant_id', $tenantId)->pluck('id'))
                ->where('product_id', $product->id)->exists()
            || \App\Models\StockAdjustmentItem::whereIn('stock_adjustment_id', \App\Models\StockAdjustment::where('tenant_id', $tenantId)->pluck('id'))
                ->where('product_id', $product->id)->exists()
            || \App\Models\StockCountItem::whereIn('stock_count_id', \App\Models\StockCount::where('tenant_id', $tenantId)->pluck('id'))
                ->where('product_id', $product->id)->exists();

        if ($blocked) {
            throw ValidationException::withMessages(['product' => 'This product has stock history or is used in transfers, adjustments, counts or bundles. Archive it instead of deleting — transaction history is never removed.']);
        }

        DB::transaction(function () use ($product, $actor, $tenantId) {
            $name = $product->name;
            foreach ($product->images as $image) {
                Storage::disk('local')->delete($image->path);
            }
            if ($product->image_path) {
                Storage::disk('local')->delete($product->image_path);
            }
            $product->variants()->delete();
            $product->priceTiers()->delete();
            $product->bundleComponents()->delete();
            $product->images()->delete();
            $product->delete();
            AuditService::log('product.deleted', $tenantId, $actor, Product::class, $product->id, ['name' => $name]);
        });
    }

    public function archiveProduct(Product $product, User $actor): Product
    {
        $product->update(['status' => 'inactive']);
        AuditService::log('product.archived', $product->tenant_id, $actor, Product::class, $product->id, null, ['name' => $product->name]);

        return $product;
    }

    /** @throws ValidationException */
    public function createVariant(Tenant $tenant, Product $product, User $actor, array $data): ProductVariant
    {
        $this->assertCodeAvailable($tenant, $data['sku'] ?? null, $data['barcode'] ?? null);

        return DB::transaction(function () use ($tenant, $product, $actor, $data) {
            $variant = ProductVariant::create([
                'tenant_id' => $tenant->id, 'product_id' => $product->id,
                'name' => $data['name'], 'attributes' => $data['attributes'] ?? null,
                'sku' => $data['sku'] ?? null, 'barcode' => $data['barcode'] ?? null,
                'purchase_price' => $data['purchase_price'] ?? 0, 'selling_price' => $data['selling_price'] ?? 0,
                'wholesale_price' => $data['wholesale_price'] ?? 0, 'tax_percent' => $data['tax_percent'] ?? $product->tax_percent,
                'min_stock' => $data['min_stock'] ?? 0, 'reorder_level' => $data['reorder_level'] ?? 0,
                'status' => $data['status'] ?? 'active',
            ]);
            AuditService::log('product.variant_created', $tenant->id, $actor, ProductVariant::class, $variant->id, null, ['product' => $product->name, 'variant' => $variant->name]);

            return $variant;
        });
    }

    /** @throws ValidationException */
    public function updateVariant(ProductVariant $variant, User $actor, array $data): ProductVariant
    {
        $this->assertCodeAvailable($variant->tenant, $data['sku'] ?? null, $data['barcode'] ?? null, null, $variant->id);
        $variant->update([
            'name' => $data['name'] ?? $variant->name,
            'attributes' => $data['attributes'] ?? $variant->attributes,
            'sku' => $data['sku'] ?? $variant->sku,
            'barcode' => $data['barcode'] ?? $variant->barcode,
            'purchase_price' => $data['purchase_price'] ?? $variant->purchase_price,
            'selling_price' => $data['selling_price'] ?? $variant->selling_price,
            'wholesale_price' => $data['wholesale_price'] ?? $variant->wholesale_price,
            'tax_percent' => $data['tax_percent'] ?? $variant->tax_percent,
            'min_stock' => $data['min_stock'] ?? $variant->min_stock,
            'reorder_level' => $data['reorder_level'] ?? $variant->reorder_level,
            'status' => $data['status'] ?? $variant->status,
        ]);
        AuditService::log('product.variant_updated', $variant->tenant_id, $actor, ProductVariant::class, $variant->id);

        return $variant->fresh();
    }

    /** @throws ValidationException */
    public function deleteVariant(ProductVariant $variant, User $actor): void
    {
        $blocked = StockMovement::where('tenant_id', $variant->tenant_id)->where('variant_id', $variant->id)->exists()
            || StockBalance::where('tenant_id', $variant->tenant_id)->where('variant_id', $variant->id)
                ->where(fn ($q) => $q->where('quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))->exists();
        if ($blocked) {
            throw ValidationException::withMessages(['variant' => 'This variant has stock history and cannot be deleted. Deactivate it instead.']);
        }
        $variant->delete();
        AuditService::log('product.variant_deleted', $variant->tenant_id, $actor, ProductVariant::class, $variant->id, ['name' => $variant->name]);
    }

    /** Store an uploaded image on the private disk; returns the storage path. */
    public function storeImage(Tenant $tenant, int $productId, $uploadedFile): string
    {
        $path = $uploadedFile->storeAs(
            "tenants/{$tenant->id}/products/{$productId}",
            \Illuminate\Support\Str::uuid().'.'.$uploadedFile->getClientOriginalExtension(),
            'local'
        );

        return $path;
    }

    private function productAttributes(Tenant $tenant, array $data, ?Product $existing = null): array
    {
        $attrs = [
            'name' => $data['name'],
            'sku' => $data['sku'] ?? null,
            'barcode' => $data['barcode'] ?? null,
            'description' => $data['description'] ?? null,
            'product_type' => $data['product_type'] ?? 'standard',
            'status' => $data['status'] ?? 'active',
            'purchase_price' => $data['purchase_price'] ?? 0,
            'selling_price' => $data['selling_price'] ?? 0,
            'wholesale_price' => $data['wholesale_price'] ?? 0,
            'tax_percent' => $data['tax_percent'] ?? 0,
            'min_stock' => $data['min_stock'] ?? 0,
            'reorder_level' => $data['reorder_level'] ?? 0,
            'attributes' => $data['attributes'] ?? null,
            'is_perishable' => $data['is_perishable'] ?? false,
            'weight_based' => $data['weight_based'] ?? false,
            'track_batch' => $data['track_batch'] ?? false,
            'track_serial' => $data['track_serial'] ?? false,
            'warranty_months' => $data['warranty_months'] ?? null,
            'manufacturer' => $data['manufacturer'] ?? null,
            'generic_name' => $data['generic_name'] ?? null,
            'strength' => $data['strength'] ?? null,
            'dosage_form' => $data['dosage_form'] ?? null,
            'requires_prescription' => $data['requires_prescription'] ?? false,
        ];

        if (! $existing) {
            $attrs['tenant_id'] = $tenant->id;
        }

        if (array_key_exists('category_id', $data)) {
            $attrs['category_id'] = $data['category_id']
                ? \App\Models\Category::where('tenant_id', $tenant->id)->findOrFail($data['category_id'])->id
                : null;
        }
        if (array_key_exists('brand_id', $data)) {
            $attrs['brand_id'] = $data['brand_id']
                ? \App\Models\Brand::where('tenant_id', $tenant->id)->findOrFail($data['brand_id'])->id
                : null;
            $attrs['brand'] = $attrs['brand_id'] ? null : ($data['brand'] ?? $existing?->brand);
        }
        if (array_key_exists('unit_id', $data)) {
            $attrs['unit_id'] = $data['unit_id']
                ? \App\Models\Unit::where('tenant_id', $tenant->id)->findOrFail($data['unit_id'])->id
                : null;
            $attrs['unit'] = $attrs['unit_id'] ? 'pcs' : ($data['unit'] ?? $existing?->unit ?? 'pcs');
        }
        if (array_key_exists('image_path', $data)) {
            $attrs['image_path'] = $data['image_path'];
        }

        return $attrs;
    }

    /** Replace all price tiers when $tiers is an array; null leaves tiers untouched. */
    private function syncPriceTiers(Tenant $tenant, Product $product, ?array $tiers): void
    {
        if ($tiers === null) {
            return;
        }
        $product->priceTiers()->delete();
        foreach ($tiers as $tier) {
            if (empty($tier['min_quantity']) || ! isset($tier['price'])) {
                continue;
            }
            ProductPriceTier::create([
                'tenant_id' => $tenant->id, 'product_id' => $product->id,
                'variant_id' => $tier['variant_id'] ?? 0,
                'min_quantity' => $tier['min_quantity'], 'price' => $tier['price'],
            ]);
        }
    }

    /** Replace all bundle components when $components is an array; null leaves them untouched. */
    private function syncBundleComponents(Tenant $tenant, Product $product, ?array $components): void
    {
        if ($components === null) {
            return;
        }
        if (! empty($components) && $product->product_type !== 'bundle') {
            $product->update(['product_type' => 'bundle']);
        }
        $product->bundleComponents()->delete();
        foreach ($components as $component) {
            $componentProduct = Product::where('tenant_id', $tenant->id)->findOrFail($component['component_product_id']);
            if ($componentProduct->id === $product->id) {
                throw ValidationException::withMessages(['bundle' => 'A bundle cannot contain itself.']);
            }
            if ((float) ($component['quantity'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['bundle' => 'Bundle component quantities must be greater than zero.']);
            }
            if ($componentProduct->isBundle()) {
                $nested = ProductBundleComponent::where('tenant_id', $tenant->id)
                    ->where('bundle_product_id', $componentProduct->id)
                    ->where('component_product_id', $product->id)->exists();
                if ($nested) {
                    throw ValidationException::withMessages(['bundle' => 'Circular bundle: this product is already inside the chosen component bundle.']);
                }
            }
            $variantId = (int) ($component['component_variant_id'] ?? 0);
            if ($variantId > 0) {
                ProductVariant::where('tenant_id', $tenant->id)->where('product_id', $componentProduct->id)->findOrFail($variantId);
            }
            ProductBundleComponent::create([
                'tenant_id' => $tenant->id, 'bundle_product_id' => $product->id,
                'component_product_id' => $componentProduct->id, 'component_variant_id' => $variantId,
                'quantity' => $component['quantity'],
            ]);
        }
    }
}
