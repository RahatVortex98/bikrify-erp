<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RegisterSession extends Model
{
    use HasFactory, BelongsToTenant;

    public const OPEN = 'open';
    public const CLOSED = 'closed';

    protected $fillable = [
        'tenant_id', 'branch_id', 'cashier_id', 'status', 'opening_cash',
        'expected_cash', 'counted_cash', 'difference', 'opened_at',
        'closed_at', 'notes',
    ];

    protected $casts = [
        'opening_cash' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'counted_cash' => 'decimal:2',
        'difference' => 'decimal:2',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function movements()
    {
        return $this->hasMany(RegisterMovement::class);
    }

    public function sales()
    {
        return $this->hasMany(Sale::class, 'register_session_id');
    }
}
