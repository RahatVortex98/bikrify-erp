<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    use HasFactory, BelongsToTenant;

    public const ASSET = 'asset';
    public const LIABILITY = 'liability';
    public const EQUITY = 'equity';
    public const INCOME = 'income';
    public const EXPENSE = 'expense';

    public const TYPES = [self::ASSET, self::LIABILITY, self::EQUITY, self::INCOME, self::EXPENSE];

    protected $fillable = [
        'tenant_id', 'parent_id', 'code', 'name', 'type', 'normal_balance',
        'description', 'is_system', 'is_active', 'is_postable',
    ];

    protected $casts = ['is_system' => 'boolean', 'is_active' => 'boolean', 'is_postable' => 'boolean'];

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('code');
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }

    /** Debit-normal for assets/expenses (incl. contra-revenue Sales Return), credit-normal otherwise. */
    public function isDebitNormal(): bool
    {
        return $this->normal_balance === 'debit';
    }
}
