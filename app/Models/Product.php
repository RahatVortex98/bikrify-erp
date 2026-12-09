<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 3: full catalog fields. The Phase 1 shell columns (name, sku,
 * barcode, description, category_id, brand string, unit string) are kept;
 * structured brand_id / unit_id relations were added in Phase 3 and the
 * legacy string columns remain as a display fallback only.
 */
class Product extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'name', 'sku', 'barcode', 'description', 'category_id',
        'brand', 'brand_id', 'unit', 'unit_id', 'purchase_price', 'selling_price',
        'wholesale_price', 'tax_percent', 'product_type', 'manufacturing_type', 'status', 'min_stock',
        'reorder_level', 'attributes', 'image_path', 'is_perishable',
        'weight_based', 'track_batch', 'track_serial', 'warranty_months',
        'manufacturer', 'generic_name', 'strength', 'dosage_form',
        'requires_prescription',
    ];

    protected $casts = [
        'purchase_price' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'wholesale_price' => 'decimal:2',
        'tax_percent' => 'decimal:2',
        'min_stock' => 'decimal:3',
        'reorder_level' => 'decimal:3',
        'attributes' => 'array',
        'is_perishable' => 'boolean',
        'weight_based' => 'boolean',
        'track_batch' => 'boolean',
        'track_serial' => 'boolean',
        'requires_prescription' => 'boolean',
    ];

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function brandModel()
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function unitModel()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function bundleComponents()
    {
        return $this->hasMany(ProductBundleComponent::class, 'bundle_product_id');
    }

    public function priceTiers()
    {
        return $this->hasMany(ProductPriceTier::class);
    }

    public function batches()
    {
        return $this->hasMany(Batch::class);
    }

    public function medicineDetail()
    {
        return $this->hasOne(MedicineDetail::class);
    }

    public function balances()
    {
        return $this->hasMany(StockBalance::class);
    }

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function isBundle(): bool
    {
        return $this->product_type === 'bundle';
    }

    public function brandName(): ?string
    {
        return $this->brandModel?->name ?? $this->brand;
    }

    public function unitName(): string
    {
        return $this->unitModel?->name ?? $this->unit;
    }

    /** Tiered price for a quantity, falling back to wholesale/retail price. */
    public function priceFor(float $quantity, int $variantId = 0): float
    {
        $tier = $this->priceTiers()
            ->where('variant_id', $variantId)
            ->where('min_quantity', '<=', $quantity)
            ->orderByDesc('min_quantity')
            ->first();

        if ($tier) {
            return (float) $tier->price;
        }

        if ($variantId > 0) {
            $variant = $this->variants()->find($variantId);
            if ($variant) {
                return $quantity >= 1 && (float) $variant->wholesale_price > 0
                    ? (float) $variant->wholesale_price
                    : (float) $variant->selling_price;
            }
        }

        return (float) $this->selling_price;
    }
}
