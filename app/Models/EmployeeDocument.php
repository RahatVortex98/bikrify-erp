<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class EmployeeDocument extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'employee_id', 'name', 'file_path', 'file_name', 'uploaded_by'];
    public function employee() { return $this->belongsTo(Employee::class); }
    public function uploader() { return $this->belongsTo(User::class, 'uploaded_by'); }
}
