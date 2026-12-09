<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class PayrollItem extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'payroll_run_id', 'employee_id', 'salary_structure_id', 'snapshot', 'gross_pay', 'deductions_total', 'advance_recovery', 'net_pay', 'status', 'paid_at'];
    protected $casts = ['snapshot' => 'array', 'gross_pay' => 'decimal:2', 'deductions_total' => 'decimal:2', 'advance_recovery' => 'decimal:2', 'net_pay' => 'decimal:2', 'paid_at' => 'datetime'];
    public function run() { return $this->belongsTo(PayrollRun::class, 'payroll_run_id'); }
    public function employee() { return $this->belongsTo(Employee::class); }
    public function salaryStructure() { return $this->belongsTo(SalaryStructure::class); }
}
