<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class AttendanceRecord extends Model
{
    use HasFactory, BelongsToTenant;
    public const PRESENT = 'present';
    public const ABSENT = 'absent';
    public const LATE = 'late';
    public const HALF_DAY = 'half_day';
    public const ON_LEAVE = 'leave';
    public const STATUSES = [self::PRESENT, self::ABSENT, self::LATE, self::HALF_DAY, self::ON_LEAVE];
    protected $fillable = ['tenant_id', 'employee_id', 'branch_id', 'work_date', 'status', 'check_in', 'check_out', 'minutes_late', 'notes', 'recorded_by'];
    protected $casts = ['work_date' => 'date'];
    public function employee() { return $this->belongsTo(Employee::class); }
    public function branch() { return $this->belongsTo(Branch::class); }
}
