<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SerialNumber extends Model
{
    use HasFactory, BelongsToTenant;

    public const IN_STOCK = 'in_stock';
    public const RESERVED = 'reserved';
    public const SOLD = 'sold';
    public const RETURNED = 'returned';
    public const DAMAGED = 'damaged';

    protected $fillable = [
        'tenant_id', 'product_id', 'variant_id', 'batch_id', 'serial_number',
        'status', 'branch_id', 'warehouse_id', 'warranty_expires_at', 'sold_at', 'notes',
    ];

    protected $casts = [
        'warranty_expires_at' => 'datetime',
        'sold_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
