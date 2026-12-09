<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SubscriptionHistory extends Model
{
    use HasFactory;

    protected $fillable = ['tenant_id', 'subscription_id', 'from_status', 'to_status', 'changed_by', 'note'];

    public function subscription()
    {
        return $this->belongsTo(Subscription::class);
    }
}
