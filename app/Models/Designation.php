<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class Designation extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'department_id', 'title', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];
    public function department() { return $this->belongsTo(Department::class); }
    public function employees() { return $this->hasMany(Employee::class); }
}
