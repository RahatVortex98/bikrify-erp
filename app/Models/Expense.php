<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Expense. A journal entry is created only when the expense is paid
 * (or approved as payable); drafts never post. Recurring fields are a
 * foundation only — no recurring transactions are auto-generated.
 */
class Expense extends Model
{
    use HasFactory, BelongsToTenant;

    public const DRAFT = 'draft';
    public const APPROVED = 'approved';
    public const PAID = 'paid';
    public const REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id', 'branch_id', 'expense_category_id', 'cash_bank_account_id',
        'supplier_id', 'title', 'amount', 'expense_date', 'payment_method',
        'payment_status', 'status', 'payee', 'description', 'attachment_path',
        'is_recurring', 'recurrence', 'created_by', 'approved_by', 'paid_at',
        'journal_entry_id', 'idempotency_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2', 'expense_date' => 'date', 'paid_at' => 'datetime',
        'is_recurring' => 'boolean',
    ];

    public function category()
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function cashBankAccount()
    {
        return $this->belongsTo(CashBankAccount::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function journalEntry()
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function isPayable(): bool
    {
        return in_array($this->status, [self::APPROVED, self::PAID], true) && $this->payment_status === 'paid';
    }
}
