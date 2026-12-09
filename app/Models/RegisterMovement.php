<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RegisterMovement extends Model
{
    use HasFactory, BelongsToTenant;

    public const SALE = 'sale';
    public const REFUND = 'refund';
    public const DEPOSIT = 'deposit';
    public const WITHDRAWAL = 'withdrawal';
    public const EXPENSE = 'expense';

    protected $fillable = [
        'tenant_id', 'register_session_id', 'type', 'amount',
        'reference_type', 'reference_id', 'notes', 'recorded_by',
    ];

    protected $casts = ['amount' => 'decimal:2'];

    public function session()
    {
        return $this->belongsTo(RegisterSession::class, 'register_session_id');
    }
}
