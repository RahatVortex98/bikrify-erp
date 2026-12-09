<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomAgreement extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id', 'name', 'modules', 'features', 'user_limit', 'branch_limit',
        'storage_limit_mb', 'price', 'billing_cycle', 'starts_at', 'ends_at',
        'support_level', 'contract_reference', 'notes', 'is_active',
    ];

    protected $casts = [
        'modules' => 'array', 'features' => 'array', 'is_active' => 'boolean',
        'starts_at' => 'date', 'ends_at' => 'date', 'price' => 'decimal:2',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }
}
