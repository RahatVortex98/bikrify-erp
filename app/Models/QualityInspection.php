<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class QualityInspection extends Model
{
    use HasFactory, BelongsToTenant;
    public const PENDING='pending'; public const PASSED='passed'; public const FAILED='failed'; public const CONDITIONAL='conditional'; public const REWORK='rework_required';
    protected $guarded=['id'];
    protected $casts=['inspected_at'=>'datetime'];
    public function order(): BelongsTo { return $this->belongsTo(ProductionOrder::class,'production_order_id'); }
    public function completion(): BelongsTo { return $this->belongsTo(ProductionCompletion::class,'production_completion_id'); }
    public function template(): BelongsTo { return $this->belongsTo(QualityTemplate::class,'quality_template_id'); }
    public function results(): HasMany { return $this->hasMany(InspectionResult::class); }
    public function isBlocking(): bool { return in_array($this->status,[self::PENDING,self::FAILED,self::CONDITIONAL,self::REWORK],true); }
}
