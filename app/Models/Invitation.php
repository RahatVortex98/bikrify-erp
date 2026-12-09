<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invitation extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id', 'email', 'role', 'token', 'invited_by',
        'expires_at', 'accepted_at', 'accepted_user_id',
    ];

    protected $casts = ['expires_at' => 'datetime', 'accepted_at' => 'datetime'];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function isUsable(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }
}
