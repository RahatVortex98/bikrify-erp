<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class Employee extends Model
{
    use HasFactory, BelongsToTenant;
    public const ACTIVE = 'active';
    public const INACTIVE = 'inactive';
    public const TERMINATED = 'terminated';
    protected $fillable = ['tenant_id', 'branch_id', 'department_id', 'designation_id', 'user_id', 'employee_code', 'name', 'phone', 'email', 'joining_date', 'employment_type', 'status', 'address', 'notes'];
    protected $casts = ['joining_date' => 'date'];
    public function branch() { return $this->belongsTo(Branch::class); }
    public function department() { return $this->belongsTo(Department::class); }
    public function designation() { return $this->belongsTo(Designation::class); }
    public function user() { return $this->belongsTo(User::class); }
    public function documents() { return $this->hasMany(EmployeeDocument::class); }
    public function salaryStructures() { return $this->hasMany(SalaryStructure::class); }
    public function attendance() { return $this->hasMany(AttendanceRecord::class); }
    public function leaveRequests() { return $this->hasMany(LeaveRequest::class); }
    public function advances() { return $this->hasMany(SalaryAdvance::class); }
    public function payrollItems() { return $this->hasMany(PayrollItem::class); }
    public function isActive(): bool { return $this->status === self::ACTIVE; }
}
