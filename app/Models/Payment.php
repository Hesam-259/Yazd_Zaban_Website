<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $fillable = ['order_id', 'gateway', 'authority', 'reference_id', 'amount', 'status', 'payload', 'verified_at', 'expires_at', 'verification_started_at', 'verification_attempts', 'verification_next_attempt_at', 'verification_lease_expires_at', 'verification_lease_token'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'verified_at' => 'datetime', 'expires_at' => 'datetime', 'verification_started_at' => 'datetime', 'verification_next_attempt_at' => 'datetime', 'verification_lease_expires_at' => 'datetime'];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
