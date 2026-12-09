<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class PrescriptionDispensing extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'prescription_id', 'prescription_item_id', 'sale_id', 'sale_item_id', 'batch_id', 'quantity', 'branch_id', 'dispensed_by', 'dispensed_at'];
    protected $casts = ['quantity' => 'decimal:4', 'dispensed_at' => 'datetime'];
    public function prescription() { return $this->belongsTo(Prescription::class); }
    public function item() { return $this->belongsTo(PrescriptionItem::class, 'prescription_item_id'); }
    public function sale() { return $this->belongsTo(Sale::class); }
    public function saleItem() { return $this->belongsTo(SaleItem::class); }
    public function batch() { return $this->belongsTo(Batch::class); }
}
