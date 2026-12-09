<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CashBankTransaction extends Model
{
    use HasFactory, BelongsToTenant;

    public const DEPOSIT = 'deposit';
    public const WITHDRAWAL = 'withdrawal';
    public const TRANSFER_OUT = 'transfer_out';
    public const TRANSFER_IN = 'transfer_in';
    public const RECEIPT = 'receipt';
    public const PAYMENT = 'payment';
    public const ADVANCE_IN = 'advance_in';
    public const ADVANCE_OUT = 'advance_out';

    protected $fillable = [
        'tenant_id', 'cash_bank_account_id', 'counterpart_cash_bank_account_id',
        'type', 'amount', 'transaction_date', 'reference', 'description',
        'journal_entry_id', 'customer_id', 'supplier_id', 'recorded_by',
        'reconciled_at', 'idempotency_key',
    ];

    protected $casts = ['amount' => 'decimal:2', 'transaction_date' => 'date', 'reconciled_at' => 'datetime'];

    public function cashBankAccount()
    {
        return $this->belongsTo(CashBankAccount::class);
    }

    public function counterpart()
    {
        return $this->belongsTo(CashBankAccount::class, 'counterpart_cash_bank_account_id');
    }

    public function journalEntry()
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
