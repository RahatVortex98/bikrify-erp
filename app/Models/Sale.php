<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Sales invoice. Completed invoices are immutable: corrections happen
 * through cancellations (reversal movements) and returns, never edits.
 * Draft/held invoices may be edited until completion.
 */
class Sale extends Model
{
    use HasFactory, BelongsToTenant;

    public const DRAFT = 'draft';
    public const HELD = 'held';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';
    public const RETURNED = 'returned';

    public const STATUSES = [self::DRAFT, self::HELD, self::COMPLETED, self::CANCELLED, self::RETURNED];

    protected $fillable = [
        'tenant_id', 'branch_id', 'warehouse_id', 'customer_id', 'cashier_id',
        'invoice_no', 'total', 'subtotal', 'discount_total', 'tax_total',
        'grand_total', 'paid', 'due', 'returned_total', 'refunded_total',
        'change_due', 'status', 'source', 'register_session_id',
        'exchanged_from_id', 'notes', 'sold_at', 'cancelled_at', 'cancelled_by',
        'cancel_reason', 'idempotency_key', 'prescription_id',
    ];

    protected $casts = [
        'total' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'paid' => 'decimal:2',
        'due' => 'decimal:2',
        'returned_total' => 'decimal:2',
        'refunded_total' => 'decimal:2',
        'change_due' => 'decimal:2',
        'sold_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }

    public function prescription()
    {
        return $this->belongsTo(Prescription::class);
    }

    public function payments()
    {
        return $this->hasMany(SalePayment::class);
    }

    public function returns()
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function registerSession()
    {
        return $this->belongsTo(RegisterSession::class, 'register_session_id');
    }

    public function exchangedFrom()
    {
        return $this->belongsTo(self::class, 'exchanged_from_id');
    }

    public function isWalkIn(): bool
    {
        return $this->customer_id === null;
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [self::DRAFT, self::HELD], true);
    }

    public function isCompleted(): bool
    {
        return in_array($this->status, [self::COMPLETED, self::RETURNED], true);
    }

    /** Amount still owed, excluding cancelled sales. Never negative. */
    public function dueAmount(): float
    {
        if ($this->status === self::CANCELLED) {
            return 0.0;
        }

        return max(0, (float) $this->grand_total - (float) $this->returned_total - (float) $this->paid);
    }
}
