<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Customer master data. Balances and dues are computed from the sales ledger (Phase 5), never stored as editable totals. */
class Customer extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'code', 'name', 'email', 'phone', 'address', 'city',
        'credit_limit', 'opening_balance', 'notes', 'status',
    ];

    protected $casts = [
        'credit_limit' => 'decimal:2',
        'opening_balance' => 'decimal:2',
    ];

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function specialPrices()
    {
        return $this->hasMany(CustomerProductPrice::class);
    }
}
