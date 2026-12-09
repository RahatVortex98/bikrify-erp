<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class Department extends Model
{
    use HasFactory, BelongsToTenant;
    protected $fillable = ['tenant_id', 'name', 'description', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];
    public function designations() { return $this->hasMany(Designation::class); }
    public function employees() { return $this->hasMany(Employee::class); }
}
