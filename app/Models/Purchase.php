<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Purchase extends Model
{
    use HasFactory, BelongsToTenant;

    public const DRAFT = 'draft';
    public const ORDERED = 'ordered';
    public const PARTIALLY_RECEIVED = 'partially_received';
    public const RECEIVED = 'received';
    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::DRAFT, self::ORDERED, self::PARTIALLY_RECEIVED, self::RECEIVED, self::CANCELLED];

    protected $fillable = [
        'tenant_id', 'supplier_id', 'branch_id', 'warehouse_id', 'reference',
        'status', 'order_date', 'expected_date', 'subtotal', 'discount_total',
        'tax_total', 'grand_total', 'paid_amount', 'returned_total', 'notes',
        'created_by', 'idempotency_key',
    ];

    protected $casts = [
        'order_date' => 'date',
        'expected_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'returned_total' => 'decimal:2',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function items()
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function receipts()
    {
        return $this->hasMany(PurchaseReceipt::class);
    }

    public function returns()
    {
        return $this->hasMany(PurchaseReturn::class);
    }

    public function payments()
    {
        return $this->hasMany(PurchasePayment::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Amount still owed: total less returns less payments. Never negative. */
    public function dueAmount(): float
    {
        return max(0, (float) $this->grand_total - (float) $this->returned_total - (float) $this->paid_amount);
    }

    public function isReceivable(): bool
    {
        return in_array($this->status, [self::ORDERED, self::PARTIALLY_RECEIVED], true);
    }

    public function isEditable(): bool
    {
        return $this->status === self::DRAFT;
    }
}
