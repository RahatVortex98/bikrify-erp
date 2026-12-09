<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountingPeriod extends Model
{
    use HasFactory, BelongsToTenant;

    public const OPEN = 'open';
    public const LOCKED = 'locked';

    protected $fillable = ['tenant_id', 'fiscal_year_id', 'name', 'start_date', 'end_date', 'status'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date'];

    public function fiscalYear()
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function isLocked(): bool
    {
        return $this->status === self::LOCKED;
    }

    public function covers(string $date): bool
    {
        return $date >= $this->start_date->toDateString() && $date <= $this->end_date->toDateString();
    }
}
