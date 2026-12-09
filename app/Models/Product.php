<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 1 shell: core identity fields only. Full catalog (variants, batches,
 * attributes, images, price lists) is Phase 3. The tenant_id + unique SKU
 * constraints and isolation behaviour are final.
 */
class Product extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'name', 'sku', 'barcode', 'description', 'category_id',
        'brand', 'unit', 'purchase_price', 'selling_price', 'tax_percent',
        'product_type', 'status', 'min_stock', 'attributes',
    ];

    protected $casts = [
        'purchase_price' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'tax_percent' => 'decimal:2',
        'min_stock' => 'decimal:3',
        'attributes' => 'array',
    ];
}
