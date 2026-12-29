<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OtpCode extends Model
{
    protected $fillable = ['phone', 'purpose', 'code_hash', 'expires_at', 'attempts', 'max_attempts', 'consumed_at', 'ip_address', 'delivery_status', 'delivery_payload', 'delivery_attempts', 'delivered_at', 'next_delivery_at', 'last_delivery_error', 'delivery_claimed_at', 'delivery_claim_token'];

    protected $hidden = ['code_hash', 'delivery_payload'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'consumed_at' => 'datetime', 'delivered_at' => 'datetime', 'next_delivery_at' => 'datetime', 'delivery_claimed_at' => 'datetime'];
    }
}
