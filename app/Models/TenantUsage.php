<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TenantUsage extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'metric', 'value', 'measured_at'];
    protected $casts = ['measured_at' => 'datetime'];
}

