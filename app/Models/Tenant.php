<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Tenant extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'slug', 'industry_profile_id', 'email', 'phone', 'address',
        'city', 'country', 'tax_id', 'logo_path', 'currency', 'timezone',
        'status', 'onboarding_step', 'onboarding_completed_at', 'notes',
    ];

    protected $casts = [
        'onboarding_completed_at' => 'datetime',
    ];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_PENDING = 'pending';

    public function industryProfile()
    {
        return $this->belongsTo(IndustryProfile::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function branches()
    {
        return $this->hasMany(Branch::class);
    }

    public function warehouses()
    {
        return $this->hasMany(Warehouse::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    public function currentSubscription()
    {
        return $this->hasOne(Subscription::class)->whereIn('status', [
            Subscription::STATUS_TRIAL, Subscription::STATUS_ACTIVE,
            Subscription::STATUS_GRACE, Subscription::STATUS_PENDING_PAYMENT,
        ])->latestOfMany();
    }

    public function entitlements()
    {
        return $this->hasMany(TenantEntitlement::class);
    }

    public function settings()
    {
        return $this->hasMany(TenantSetting::class);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        $row = $this->settings->firstWhere('key', $key);
        return $row ? $row->value : $default;
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }
}
