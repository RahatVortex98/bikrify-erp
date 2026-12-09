<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class MedicineDetail extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'product_id', 'pharma_category', 'registration_number', 'storage_instructions', 'temperature_sensitive', 'pack_size', 'pack_unit_id'];
    protected $casts = ['temperature_sensitive' => 'boolean', 'pack_size' => 'decimal:4'];
    public function product() { return $this->belongsTo(Product::class); }
    public function packUnit() { return $this->belongsTo(Unit::class, 'pack_unit_id'); }
}
