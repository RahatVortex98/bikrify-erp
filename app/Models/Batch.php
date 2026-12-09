<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Batch extends Model
{
    use HasFactory, BelongsToTenant;

    public const ACTIVE = 'active';
    public const QUARANTINED = 'quarantined';
    public const RECALLED = 'recalled';
    public const EXPIRED = 'expired';
    public const DEPLETED = 'depleted';
    public const BLOCKING_STATUSES = [self::QUARANTINED, self::RECALLED];

    protected $fillable = [
        'tenant_id', 'product_id', 'variant_id', 'batch_number', 'supplier_id',
        'manufacture_date', 'expiry_date', 'cost_price', 'notes',
        'status', 'manufacturer', 'recall_id',
        'quarantined_by', 'quarantined_at', 'quarantine_reason',
        'released_by', 'released_at',
    ];

    protected $casts = [
        'manufacture_date' => 'date',
        'expiry_date' => 'date',
        'cost_price' => 'decimal:2',
        'quarantined_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function recall()
    {
        return $this->belongsTo(BatchRecall::class, 'recall_id');
    }

    /** Expired once the expiry date has passed; a batch expiring today is still sellable today. */
    public function isExpired(): bool
    {
        return $this->expiry_date !== null && $this->expiry_date->lt(now()->startOfDay());
    }

    /** Quarantined or recalled batches must never be sold, dispensed or transferred. */
    public function isBlockedForSale(): bool
    {
        return $this->isExpired() || in_array($this->status, self::BLOCKING_STATUSES, true);
    }

    /** Display status: expiry overrides the stored status; stock level is resolved by reports. */
    public function effectiveStatus(): string
    {
        if ($this->isExpired()) {
            return self::EXPIRED;
        }

        return $this->status;
    }

    public function scopeExpiringSoon($query, int $days = 30)
    {
        return $query->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', now()->toDateString())
            ->whereDate('expiry_date', '<=', now()->addDays($days)->toDateString());
    }
}
