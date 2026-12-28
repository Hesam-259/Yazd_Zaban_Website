<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscussionRegistration extends Model
{
    protected $fillable = ['discussion_session_id', 'user_id', 'order_id', 'status', 'payment_status', 'booked_at', 'cancelled_at'];

    protected function casts(): array
    {
        return ['booked_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function session()
    {
        return $this->belongsTo(DiscussionSession::class, 'discussion_session_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
