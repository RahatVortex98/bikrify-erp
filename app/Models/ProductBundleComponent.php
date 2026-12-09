<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductBundleComponent extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'bundle_product_id', 'component_product_id', 'component_variant_id', 'quantity'];
    protected $casts = ['quantity' => 'decimal:4'];

    public function bundle()
    {
        return $this->belongsTo(Product::class, 'bundle_product_id');
    }

    public function component()
    {
        return $this->belongsTo(Product::class, 'component_product_id');
    }

    public function componentVariant()
    {
        return $this->belongsTo(ProductVariant::class, 'component_variant_id');
    }
}
