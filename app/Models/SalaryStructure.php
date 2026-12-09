<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class SalaryStructure extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'employee_id', 'effective_from', 'effective_to', 'basic_salary', 'notes', 'created_by'];
    protected $casts = ['effective_from' => 'date', 'effective_to' => 'date', 'basic_salary' => 'decimal:2'];
    public function employee() { return $this->belongsTo(Employee::class); }
    public function components() { return $this->hasMany(SalaryComponent::class)->orderBy('sort_order')->orderBy('id'); }
    public function payrollItems() { return $this->hasMany(PayrollItem::class); }
    public function covers(string $date): bool
    {
        return $this->effective_from->toDateString() <= $date
            && ($this->effective_to === null || $this->effective_to->toDateString() >= $date);
    }
}
