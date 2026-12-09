<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockCountItem extends Model
{
    use HasFactory;

    protected $fillable = ['stock_count_id', 'product_id', 'variant_id', 'batch_id', 'system_quantity', 'counted_quantity', 'unit_cost'];
    protected $casts = ['system_quantity' => 'decimal:4', 'counted_quantity' => 'decimal:4', 'unit_cost' => 'decimal:4'];

    public function count()
    {
        return $this->belongsTo(StockCount::class, 'stock_count_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function batch()
    {
        return $this->belongsTo(Batch::class, 'batch_id');
    }

    public function variance(): ?float
    {
        return $this->counted_quantity === null ? null : (float) $this->counted_quantity - (float) $this->system_quantity;
    }
}
