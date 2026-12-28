<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassBooking extends Model
{
    protected $fillable = ['class_slot_id', 'user_id', 'order_id', 'status', 'payment_status', 'notes', 'booked_at', 'cancelled_at'];

    protected function casts(): array
    {
        return ['booked_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function slot()
    {
        return $this->belongsTo(ClassSlot::class, 'class_slot_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
