<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassSlot extends Model
{
    protected $fillable = [
        'teacher_id', 'title', 'type', 'level', 'format', 'starts_at', 'ends_at', 'capacity', 'price',
        'location', 'meeting_url', 'is_published',
    ];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'is_published' => 'boolean', 'price' => 'integer'];
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function bookings()
    {
        return $this->hasMany(ClassBooking::class);
    }

    public function confirmedCount(): int
    {
        return $this->bookings()->where('status', 'confirmed')->count();
    }

    public function seatsLeft(): int
    {
        return max(0, $this->capacity - $this->confirmedCount());
    }

    public function isFree(): bool
    {
        return (int) $this->price === 0;
    }
}
