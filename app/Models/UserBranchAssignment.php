<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserBranchAssignment extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = ['tenant_id', 'user_id', 'branch_id'];
}
