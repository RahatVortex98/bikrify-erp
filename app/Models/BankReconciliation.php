<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BankReconciliation extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'cash_bank_account_id', 'statement_date', 'statement_balance',
        'book_balance', 'difference', 'notes', 'reconciled_by',
    ];

    protected $casts = [
        'statement_date' => 'date', 'statement_balance' => 'decimal:2',
        'book_balance' => 'decimal:2', 'difference' => 'decimal:2',
    ];

    public function cashBankAccount()
    {
        return $this->belongsTo(CashBankAccount::class);
    }
}
