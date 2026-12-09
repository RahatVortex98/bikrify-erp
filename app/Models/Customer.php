<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Phase 1 shell — full ledger / statements in Phase 3. */
class Customer extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'email', 'phone', 'address', 'city', 'credit_limit', 'status'];
    protected $casts = ['credit_limit' => 'decimal:2'];
}
