<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class ProductionCompletion extends Model
{
    use HasFactory, BelongsToTenant;
    protected $guarded=['id'];
    protected $casts=['quantity_good'=>'decimal:4','quantity_rejected'=>'decimal:4','quantity_damaged'=>'decimal:4','unit_cost'=>'decimal:4','total_cost'=>'decimal:2','completed_at'=>'datetime','corrected_at'=>'datetime','is_corrected'=>'boolean','is_recovery'=>'boolean'];
    public function order(): BelongsTo { return $this->belongsTo(ProductionOrder::class,'production_order_id'); }
    public function batch(): BelongsTo { return $this->belongsTo(Batch::class); }
    public function inspections(): HasMany { return $this->hasMany(QualityInspection::class,'production_completion_id'); }
}
