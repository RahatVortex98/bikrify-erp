<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SaleReturn extends Model
{
    use HasFactory, BelongsToTenant;

    public const REFUND_NONE = 'none';
    public const REFUND_STORE_CREDIT = 'store_credit';

    protected $fillable = [
        'tenant_id', 'sale_id', 'branch_id', 'warehouse_id', 'return_no',
        'reason', 'total_value', 'refund_method', 'refund_amount',
        'store_credit_amount', 'exchange_sale_id', 'returned_by', 'idempotency_key',
    ];

    protected $casts = [
        'total_value' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'store_credit_amount' => 'decimal:2',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function items()
    {
        return $this->hasMany(SaleReturnItem::class);
    }

    public function exchangeSale()
    {
        return $this->belongsTo(Sale::class, 'exchange_sale_id');
    }
}
