<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Enrollment extends Model
{
    protected $fillable = ['user_id', 'course_id', 'source', 'status', 'enrolled_at', 'completed_at', 'cycle_started_at', 'current_cycle_id'];

    protected function casts(): array
    {
        return ['enrolled_at' => 'datetime', 'completed_at' => 'datetime', 'cycle_started_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function cycles()
    {
        return $this->hasMany(EnrollmentCycle::class)->orderBy('id');
    }

    public function currentCycle()
    {
        return $this->belongsTo(EnrollmentCycle::class, 'current_cycle_id');
    }
}
