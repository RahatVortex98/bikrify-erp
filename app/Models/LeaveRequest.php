<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class LeaveRequest extends Model
{
    use HasFactory, BelongsToTenant;
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    protected $fillable = ['tenant_id', 'employee_id', 'leave_type_id', 'start_date', 'end_date', 'total_days', 'status', 'reason', 'reviewed_by', 'reviewed_at'];
    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'total_days' => 'decimal:2', 'reviewed_at' => 'datetime'];
    public function employee() { return $this->belongsTo(Employee::class); }
    public function leaveType() { return $this->belongsTo(LeaveType::class); }
    public function reviewer() { return $this->belongsTo(User::class, 'reviewed_by'); }
}
