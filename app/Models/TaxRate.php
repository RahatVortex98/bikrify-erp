<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Configurable tax/VAT rate. Rates are configuration only: sale and
 * purchase journals post the tax_total computed by the operational
 * services to the VAT payable mapping account. No NBR/Mushak or VAT
 * compliance is claimed.
 */
class TaxRate extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'name', 'rate', 'account_id', 'effective_from', 'effective_to', 'is_active',
    ];

    protected $casts = ['rate' => 'decimal:2', 'effective_from' => 'date', 'effective_to' => 'date', 'is_active' => 'boolean'];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function isEffectiveOn(string $date): bool
    {
        return $this->is_active
            && $date >= $this->effective_from->toDateString()
            && ($this->effective_to === null || $date <= $this->effective_to->toDateString());
    }
}
