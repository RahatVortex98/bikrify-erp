<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FiscalYear extends Model
{
    use HasFactory, BelongsToTenant;

    public const OPEN = 'open';
    public const CLOSED = 'closed';

    protected $fillable = ['tenant_id', 'name', 'start_date', 'end_date', 'status', 'is_default'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'is_default' => 'boolean'];

    public function periods()
    {
        return $this->hasMany(AccountingPeriod::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }
}
