<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class MaterialIssue extends Model
{
    use HasFactory, BelongsToTenant;
    public const ISSUE='issue'; public const RETURN='return';
    protected $guarded=['id'];
    protected $casts=['quantity'=>'decimal:4','issue_date'=>'date'];
    public function order(): BelongsTo { return $this->belongsTo(ProductionOrder::class,'production_order_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function batch(): BelongsTo { return $this->belongsTo(Batch::class); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
}
