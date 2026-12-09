<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class InspectionResult extends Model
{
    use HasFactory, BelongsToTenant;
    protected $guarded=['id'];
    protected $casts=['passed'=>'boolean'];
    public function inspection(): BelongsTo { return $this->belongsTo(QualityInspection::class,'quality_inspection_id'); }
    public function checkpoint(): BelongsTo { return $this->belongsTo(QualityCheckpoint::class,'quality_checkpoint_id'); }
}
