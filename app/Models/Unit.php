<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'symbol', 'base_unit_id', 'conversion_factor', 'is_active'];
    protected $casts = ['is_active' => 'boolean', 'conversion_factor' => 'decimal:4'];

    public function baseUnit()
    {
        return $this->belongsTo(self::class, 'base_unit_id');
    }

    public function derivedUnits()
    {
        return $this->hasMany(self::class, 'base_unit_id');
    }

    /** Quantity in base units for one of this unit (e.g. 1 carton = 24 pcs). */
    public function toBase(float $quantity): float
    {
        return $quantity * (float) $this->conversion_factor;
    }
}
