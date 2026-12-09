<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Supplier master data. Balances are computed from the purchase ledger (Phase 4), never stored as editable totals. */
class Supplier extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'code', 'name', 'contact_person', 'email', 'phone',
        'address', 'city', 'tax_id', 'credit_limit', 'payment_terms_days',
        'opening_balance', 'notes', 'status',
    ];

    protected $casts = [
        'credit_limit' => 'decimal:2',
        'opening_balance' => 'decimal:2',
    ];

    public function purchases()
    {
        return $this->hasMany(Purchase::class);
    }

    public function payments()
    {
        return $this->hasMany(PurchasePayment::class);
    }
}
