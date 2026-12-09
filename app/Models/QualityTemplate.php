<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class QualityTemplate extends Model
{
    use HasFactory, BelongsToTenant;
    protected $guarded=['id'];
    protected $casts=['is_active'=>'boolean'];
    public function checkpoints(): HasMany { return $this->hasMany(QualityCheckpoint::class)->orderBy('sort_order'); }
    public function inspections(): HasMany { return $this->hasMany(QualityInspection::class); }
}
