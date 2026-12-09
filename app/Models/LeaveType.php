<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class LeaveType extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'name', 'days_per_year', 'is_paid', 'is_active'];
    protected $casts = ['is_paid' => 'boolean', 'is_active' => 'boolean'];
    public function requests() { return $this->hasMany(LeaveRequest::class); }
}
