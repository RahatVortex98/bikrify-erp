<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FeatureRegistry extends Model
{
    use HasFactory;

    protected $fillable = ['key', 'name', 'description', 'module_key', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];
}
