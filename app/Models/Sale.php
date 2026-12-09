<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 1 shell for dashboard KPIs only. Real POS/sale processing
 * (items, payments, stock movements, idempotency) is Phase 3.
 */
class Sale extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'customer_id', 'invoice_no', 'total',
        'paid', 'due', 'status', 'sold_at', 'idempotency_key',
    ];

    protected $casts = [
        'total' => 'decimal:2',
        'paid' => 'decimal:2',
        'due' => 'decimal:2',
        'sold_at' => 'datetime',
    ];
}
