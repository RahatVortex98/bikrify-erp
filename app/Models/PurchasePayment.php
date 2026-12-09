<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PurchasePayment extends Model
{
    use HasFactory, BelongsToTenant;

    public const METHODS = ['cash', 'bank', 'bkash', 'nagad', 'card', 'advance', 'other'];

    protected $fillable = [
        'tenant_id', 'purchase_id', 'supplier_id', 'branch_id', 'amount',
        'payment_method', 'reference', 'paid_at', 'notes', 'recorded_by',
        'idempotency_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'date',
    ];

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
