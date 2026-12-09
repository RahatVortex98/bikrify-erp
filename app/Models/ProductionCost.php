<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class ProductionCost extends Model
{
    use HasFactory, BelongsToTenant;
    public const MATERIAL='material'; public const LABOUR='labour'; public const PACKAGING='packaging'; public const OVERHEAD='overhead'; public const OTHER='other';
    protected $guarded=['id'];
    protected $casts=['amount'=>'decimal:2','is_estimate'=>'boolean'];
    public function order(): BelongsTo { return $this->belongsTo(ProductionOrder::class,'production_order_id'); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
    public function cashBankAccount(): BelongsTo { return $this->belongsTo(CashBankAccount::class); }
}
