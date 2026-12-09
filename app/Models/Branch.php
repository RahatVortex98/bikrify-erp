<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'code', 'address', 'city', 'phone', 'email', 'is_main', 'is_active'];
    protected $casts = ['is_main' => 'boolean', 'is_active' => 'boolean'];

    public function warehouses()
    {
        return $this->hasMany(Warehouse::class);
    }
}
