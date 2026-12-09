<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class ProductionOrder extends Model
{
    use HasFactory, BelongsToTenant;
    public const DRAFT='draft'; public const APPROVED='approved'; public const RELEASED='released'; public const IN_PROGRESS='in_progress'; public const PARTIALLY_COMPLETED='partially_completed'; public const COMPLETED='completed'; public const CANCELLED='cancelled';
    protected $guarded=['id'];
    protected $casts=['planned_quantity'=>'decimal:4','produced_quantity'=>'decimal:4','bom_snapshot'=>'array','planned_start'=>'date','planned_finish'=>'date','actual_start'=>'datetime','actual_finish'=>'datetime'];
    public function plan(): BelongsTo { return $this->belongsTo(ProductionPlan::class,'production_plan_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function bom(): BelongsTo { return $this->belongsTo(Bom::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function issues(): HasMany { return $this->hasMany(MaterialIssue::class); }
    public function completions(): HasMany { return $this->hasMany(ProductionCompletion::class); }
    public function costs(): HasMany { return $this->hasMany(ProductionCost::class); }
    public function logs(): HasMany { return $this->hasMany(ProductionLog::class); }
    public function inspections(): HasMany { return $this->hasMany(QualityInspection::class); }
    public function reworkOrders(): HasMany { return $this->hasMany(ReworkOrder::class); }
    public function scrapRecords(): HasMany { return $this->hasMany(ScrapRecord::class); }
    public function isOpen(): bool { return in_array($this->status,[self::RELEASED,self::IN_PROGRESS,self::PARTIALLY_COMPLETED],true); }
}
