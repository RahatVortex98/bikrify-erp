<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Immutable stock ledger. Rows are only ever inserted, never updated or
 * deleted. Corrections are new reversing movements, never edits.
 */
class StockMovement extends Model
{
    use HasFactory, BelongsToTenant;

    public $timestamps = false;

    public const OPENING = 'opening';
    public const PURCHASE_IN = 'purchase_in';
    public const SALE_OUT = 'sale_out';
    public const TRANSFER_IN = 'transfer_in';
    public const TRANSFER_OUT = 'transfer_out';
    public const ADJUSTMENT_IN = 'adjustment_in';
    public const ADJUSTMENT_OUT = 'adjustment_out';
    public const COUNT_IN = 'count_in';
    public const COUNT_OUT = 'count_out';
    public const RETURN_IN = 'return_in';
    public const RETURN_OUT = 'return_out';
    public const DAMAGE_OUT = 'damage_out';
    public const PRODUCTION_IN = 'production_in';
    public const PRODUCTION_OUT = 'production_out';
    public const PRODUCTION_RETURN = 'production_return';

    public const IN_TYPES = [self::OPENING, self::PURCHASE_IN, self::TRANSFER_IN, self::ADJUSTMENT_IN, self::COUNT_IN, self::RETURN_IN, self::PRODUCTION_IN, self::PRODUCTION_RETURN];
    public const OUT_TYPES = [self::SALE_OUT, self::TRANSFER_OUT, self::ADJUSTMENT_OUT, self::COUNT_OUT, self::DAMAGE_OUT, self::RETURN_OUT, self::PRODUCTION_OUT];

    protected $fillable = [
        'tenant_id', 'branch_id', 'warehouse_id', 'product_id', 'variant_id',
        'batch_id', 'movement_type', 'reference_type', 'reference_id',
        'quantity', 'unit_cost', 'total_cost', 'balance_after', 'reason',
        'performed_by', 'idempotency_key', 'created_at',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'total_cost' => 'decimal:2',
        'balance_after' => 'decimal:4',
        'created_at' => 'datetime',
    ];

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

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function performer()
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    public function isInbound(): bool
    {
        return in_array($this->movement_type, self::IN_TYPES, true);
    }
}
