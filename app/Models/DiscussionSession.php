<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscussionSession extends Model
{
    protected $fillable = [
        'teacher_id', 'created_by', 'title', 'slug', 'description', 'topic', 'topic_category', 'level',
        'starts_at', 'ends_at', 'format', 'meeting_url', 'location', 'capacity', 'price', 'sale_price',
        'registration_deadline', 'cancellation_hours', 'status', 'is_published',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime', 'ends_at' => 'datetime', 'registration_deadline' => 'datetime',
            'is_published' => 'boolean', 'price' => 'integer', 'sale_price' => 'integer',
        ];
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function registrations()
    {
        return $this->hasMany(DiscussionRegistration::class);
    }

    public function records()
    {
        return $this->hasMany(SessionRecord::class);
    }

    public function finalPrice(): int
    {
        return $this->sale_price !== null && $this->sale_price < $this->price ? (int) $this->sale_price : (int) $this->price;
    }

    public function isFree(): bool
    {
        return $this->finalPrice() === 0;
    }

    /** Registration statuses that occupy a seat, shared by all capacity displays and checks. */
    public const OCCUPYING_STATUSES = ['confirmed', 'pending_payment'];

    public function occupiedCount(): int
    {
        return $this->registrations()->whereIn('status', self::OCCUPYING_STATUSES)->count();
    }

    public function confirmedCount(): int
    {
        return $this->occupiedCount();
    }

    public function seatsLeft(): int
    {
        return max(0, $this->capacity - $this->occupiedCount());
    }

    public function isOpenForRegistration(): bool
    {
        if (! $this->is_published || in_array($this->status, ['cancelled', 'completed'], true)) {
            return false;
        }
        if ($this->starts_at->isPast()) {
            return false;
        }

        return ! ($this->registration_deadline && $this->registration_deadline->isPast());
    }

    public function scopeUpcoming($q)
    {
        return $q->where('is_published', true)->where('starts_at', '>=', now())->whereNotIn('status', ['cancelled', 'completed']);
    }
}
