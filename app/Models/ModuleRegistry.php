<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ModuleRegistry extends Model
{
    use HasFactory;

    protected $fillable = ['key', 'name', 'description', 'icon', 'route_name', 'is_active', 'sort_order'];
    protected $casts = ['is_active' => 'boolean'];
}
