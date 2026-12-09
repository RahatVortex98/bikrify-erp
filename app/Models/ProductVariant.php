<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductVariant extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'product_id', 'name', 'attributes', 'sku', 'barcode',
        'purchase_price', 'selling_price', 'wholesale_price', 'tax_percent',
        'min_stock', 'reorder_level', 'status',
    ];

    protected $casts = [
        'attributes' => 'array',
        'purchase_price' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'wholesale_price' => 'decimal:2',
        'tax_percent' => 'decimal:2',
        'min_stock' => 'decimal:3',
        'reorder_level' => 'decimal:3',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function balances()
    {
        return $this->hasMany(StockBalance::class, 'variant_id');
    }

    public function priceTiers()
    {
        return $this->hasMany(ProductPriceTier::class, 'variant_id');
    }
}
