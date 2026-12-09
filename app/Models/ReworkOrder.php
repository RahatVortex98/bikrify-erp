<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class ReworkOrder extends Model
{
    use HasFactory, BelongsToTenant;
    public const DRAFT='draft'; public const IN_PROGRESS='in_progress'; public const COMPLETED='completed'; public const CANCELLED='cancelled';
    protected $guarded=['id'];
    protected $casts=['quantity'=>'decimal:4','completed_at'=>'datetime'];
    public function order(): BelongsTo { return $this->belongsTo(ProductionOrder::class,'production_order_id'); }
    public function completion(): BelongsTo { return $this->belongsTo(ProductionCompletion::class,'production_completion_id'); }
}
