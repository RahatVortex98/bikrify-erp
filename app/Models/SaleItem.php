<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SaleItem extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'sale_id', 'product_id', 'prescription_item_id', 'variant_id', 'unit_name',
        'unit_factor', 'quantity', 'base_quantity', 'unit_price', 'unit_cost',
        'discount_amount', 'tax_percent', 'line_total', 'returned_quantity',
        'serial_numbers', 'prescription_ref',
    ];

    protected $casts = [
        'unit_factor' => 'decimal:4',
        'quantity' => 'decimal:4',
        'base_quantity' => 'decimal:4',
        'unit_price' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'discount_amount' => 'decimal:2',
        'tax_percent' => 'decimal:2',
        'line_total' => 'decimal:2',
        'returned_quantity' => 'decimal:4',
        'serial_numbers' => 'array',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /** Base-unit quantity still returnable. */
    public function returnableQuantity(): float
    {
        return max(0, (float) $this->base_quantity - (float) $this->returned_quantity);
    }
}
