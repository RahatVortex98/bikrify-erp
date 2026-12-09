<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class ProductionLog extends Model
{
    use HasFactory, BelongsToTenant;
    protected $guarded=['id'];
    protected $casts=['quantity_produced'=>'decimal:4','recorded_at'=>'datetime'];
    public function order(): BelongsTo { return $this->belongsTo(ProductionOrder::class,'production_order_id'); }
}
