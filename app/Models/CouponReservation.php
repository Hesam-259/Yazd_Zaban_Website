<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CouponReservation extends Model
{
    protected $fillable = ['coupon_id', 'order_id', 'user_id', 'expires_at', 'consumed_at', 'released_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'consumed_at' => 'datetime', 'released_at' => 'datetime'];
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function scopeActive($q)
    {
        return $q->whereNull('consumed_at')->whereNull('released_at')->where('expires_at', '>', now());
    }
}
