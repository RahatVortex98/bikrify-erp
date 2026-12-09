<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TenantEntitlement extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'module_key', 'feature_key', 'enabled', 'source', 'expires_at'];
    protected $casts = ['enabled' => 'boolean', 'expires_at' => 'datetime'];
}

