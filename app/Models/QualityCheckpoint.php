<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class QualityCheckpoint extends Model
{
    use HasFactory, BelongsToTenant;
    protected $guarded=['id'];
    protected $casts=['is_required'=>'boolean'];
    public function template(): BelongsTo { return $this->belongsTo(QualityTemplate::class,'quality_template_id'); }
}
