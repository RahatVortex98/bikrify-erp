<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomerProductPrice extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'customer_id', 'product_id', 'variant_id', 'price'];

    protected $casts = ['price' => 'decimal:4'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
