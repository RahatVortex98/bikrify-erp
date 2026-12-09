<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Journal header. Posted entries are immutable: corrections use a
 * reversal entry (type 'reversal', reversal_of_id set). Drafts may be
 * edited or deleted. Reference numbers are unique per tenant.
 */
class JournalEntry extends Model
{
    use HasFactory, BelongsToTenant;

    public const DRAFT = 'draft';
    public const POSTED = 'posted';
    public const REVERSED = 'reversed';

    public const MANUAL = 'manual';
    public const SALE = 'sale';
    public const PURCHASE = 'purchase';
    public const PAYMENT = 'payment';
    public const RETURN = 'return';
    public const EXPENSE = 'expense';
    public const TRANSFER = 'transfer';
    public const OPENING = 'opening';
    public const REVERSAL = 'reversal';
    public const REGISTER = 'register';
    public const CLOSING = 'closing';
    public const PAYROLL = 'payroll';
    public const PRODUCTION = 'production';

    protected $fillable = [
        'tenant_id', 'branch_id', 'reference', 'entry_date', 'type',
        'source_type', 'source_id', 'status', 'description',
        'created_by', 'posted_by', 'posted_at', 'reversed_by', 'reversed_at',
        'reversal_of_id', 'idempotency_key',
    ];

    protected $casts = ['entry_date' => 'date', 'posted_at' => 'datetime', 'reversed_at' => 'datetime'];

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function poster()
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function reversalOf()
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversals()
    {
        return $this->hasMany(self::class, 'reversal_of_id');
    }

    public function isPosted(): bool
    {
        return $this->status === self::POSTED;
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function totalDebit(): string
    {
        return number_format((float) $this->lines->sum('debit'), 2, '.', '');
    }

    public function totalCredit(): string
    {
        return number_format((float) $this->lines->sum('credit'), 2, '.', '');
    }
}
