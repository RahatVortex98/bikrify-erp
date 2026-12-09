<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class ProductionPlan extends Model
{
    use HasFactory, BelongsToTenant;
    public const DRAFT='draft'; public const SUBMITTED='submitted'; public const APPROVED='approved'; public const RELEASED='released'; public const CANCELLED='cancelled';
    protected $guarded=['id'];
    protected $casts=['planned_quantity'=>'decimal:4','required_date'=>'date'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function bom(): BelongsTo { return $this->belongsTo(Bom::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function orders(): HasMany { return $this->hasMany(ProductionOrder::class,'production_plan_id'); }
}
