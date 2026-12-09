<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class IndustryProfile extends Model
{
    use HasFactory;

    protected $fillable = ['slug', 'name', 'description', 'modules', 'product_attributes', 'inventory_behaviour', 'pos_layout', 'report_keys', 'is_active', 'sort_order'];

    protected $casts = [
        'modules' => 'array',
        'product_attributes' => 'array',
        'inventory_behaviour' => 'array',
        'pos_layout' => 'array',
        'report_keys' => 'array',
        'is_active' => 'boolean',
    ];

    public function tenants()
    {
        return $this->hasMany(Tenant::class);
    }
}
