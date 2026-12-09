<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductPriceTier extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'product_id', 'variant_id', 'min_quantity', 'price'];
    protected $casts = ['min_quantity' => 'decimal:3', 'price' => 'decimal:2'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
