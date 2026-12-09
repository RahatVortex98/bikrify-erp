<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class ScrapRecord extends Model
{
    use HasFactory, BelongsToTenant;
    protected $guarded=['id'];
    protected $casts=['quantity'=>'decimal:4','cost_amount'=>'decimal:2','recorded_at'=>'datetime'];
    public function order(): BelongsTo { return $this->belongsTo(ProductionOrder::class,'production_order_id'); }
    public function completion(): BelongsTo { return $this->belongsTo(ProductionCompletion::class,'production_completion_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
