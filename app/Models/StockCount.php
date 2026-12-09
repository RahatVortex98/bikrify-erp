<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockCount extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'reference', 'branch_id', 'warehouse_id', 'status', 'counted_by', 'approved_by', 'notes'];

    public function items()
    {
        return $this->hasMany(StockCountItem::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
