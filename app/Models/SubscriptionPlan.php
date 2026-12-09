<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SubscriptionPlan extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'slug', 'description', 'monthly_price', 'yearly_price',
        'trial_days', 'user_limit', 'branch_limit', 'product_limit', 'storage_limit_mb',
        'grace_period_days', 'discount_percent', 'is_active', 'is_archived', 'sort_order',
    ];

    protected $casts = [
        'monthly_price' => 'decimal:2',
        'yearly_price' => 'decimal:2',
        'is_active' => 'boolean',
        'is_archived' => 'boolean',
    ];

    public function modules()
    {
        return $this->belongsToMany(ModuleRegistry::class, 'plan_modules', 'plan_id', 'module_id')->withTimestamps();
    }

    public function features()
    {
        return $this->belongsToMany(FeatureRegistry::class, 'plan_features', 'plan_id', 'feature_id')->withTimestamps();
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class, 'plan_id');
    }
}
