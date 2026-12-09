<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Bom extends Model
{
    use HasFactory, BelongsToTenant;
    public const DRAFT='draft'; public const PENDING='pending_approval'; public const APPROVED='approved'; public const ACTIVE='active'; public const ARCHIVED='archived';
    protected $guarded=['id'];
    protected $casts=['production_quantity'=>'decimal:4','wastage_percent'=>'decimal:2','effective_from'=>'date','effective_to'=>'date','approved_at'=>'datetime'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function lines(): HasMany { return $this->hasMany(BomLine::class)->orderBy('sort_order'); }
    public function unit(): BelongsTo { return $this->belongsTo(Unit::class); }
}
