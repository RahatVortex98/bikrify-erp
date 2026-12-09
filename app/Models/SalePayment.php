<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SalePayment extends Model
{
    use HasFactory, BelongsToTenant;

    public const PAYMENT = 'payment';
    public const REFUND = 'refund';

    public const METHODS = ['cash', 'card', 'bank', 'bkash', 'nagad', 'store_credit', 'advance', 'other'];

    protected $fillable = [
        'tenant_id', 'sale_id', 'kind', 'amount', 'payment_method',
        'reference', 'paid_at', 'recorded_by', 'idempotency_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'date',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
