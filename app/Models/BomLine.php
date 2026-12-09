<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class BomLine extends Model
{
    use HasFactory, BelongsToTenant;
    protected $guarded=['id'];
    protected $casts=['quantity'=>'decimal:4','wastage_percent'=>'decimal:2'];
    public function bom(): BelongsTo { return $this->belongsTo(Bom::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function substitute(): BelongsTo { return $this->belongsTo(Product::class,'substitute_product_id'); }
    public function unit(): BelongsTo { return $this->belongsTo(Unit::class); }
}
