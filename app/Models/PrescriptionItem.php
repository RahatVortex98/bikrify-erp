<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class PrescriptionItem extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'prescription_id', 'product_id', 'strength', 'dosage_instructions', 'frequency', 'duration', 'quantity_prescribed', 'quantity_dispensed', 'refills_allowed', 'refills_used', 'verification_status', 'verified_by', 'verified_at'];
    protected $casts = ['quantity_prescribed' => 'decimal:4', 'quantity_dispensed' => 'decimal:4', 'verified_at' => 'datetime'];
    public function prescription() { return $this->belongsTo(Prescription::class); }
    public function product() { return $this->belongsTo(Product::class); }
    public function dispensings() { return $this->hasMany(PrescriptionDispensing::class); }
    public function remaining(): string
    {
        $remaining = (float) $this->quantity_prescribed - (float) $this->quantity_dispensed;
        return number_format(max(0, $remaining), 4, '.', '');
    }
    public function isFullyDispensed(): bool
    {
        return (float) $this->quantity_dispensed + 0.0001 >= (float) $this->quantity_prescribed;
    }
}
