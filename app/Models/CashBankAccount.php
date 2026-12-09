<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CashBankAccount extends Model
{
    use HasFactory, BelongsToTenant;

    public const CASH = 'cash';
    public const BANK = 'bank';

    protected $fillable = [
        'tenant_id', 'branch_id', 'account_id', 'name', 'type', 'provider',
        'account_number', 'opening_balance', 'is_active',
    ];

    protected $casts = ['opening_balance' => 'decimal:2', 'is_active' => 'boolean'];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function transactions()
    {
        return $this->hasMany(CashBankTransaction::class);
    }
}
