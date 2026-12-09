<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'tenant_id', 'is_platform_admin',
        'role', 'phone', 'status',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_platform_admin' => 'boolean',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'user_roles')->withTimestamps();
    }

    public function branchAssignments()
    {
        return $this->hasMany(UserBranchAssignment::class);
    }

    public function branches()
    {
        return $this->belongsToMany(Branch::class, 'user_branch_assignments')->withTimestamps();
    }

    public function isPlatformAdmin(): bool
    {
        return (bool) $this->is_platform_admin;
    }

    public function isTenantOwner(): bool
    {
        return $this->role === 'owner';
    }

    /** Permission check via assigned roles (tenant-scoped roles only). */
    public function hasPermission(string $key): bool
    {
        if ($this->isPlatformAdmin()) {
            return true;
        }
        if ($this->isTenantOwner()) {
            return true;
        }
        return $this->roles()
            ->whereHas('permissions', fn ($q) => $q->where('key', $key))
            ->exists();
    }
}
