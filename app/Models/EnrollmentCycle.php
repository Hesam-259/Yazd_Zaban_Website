<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EnrollmentCycle extends Model
{
    protected $fillable = ['enrollment_id', 'user_id', 'course_id', 'source', 'status', 'started_at', 'completed_at', 'ended_at', 'order_id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'completed_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function enrollment()
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function lessonProgress()
    {
        return $this->hasMany(LessonProgress::class, 'cycle_id');
    }

    public function attempts()
    {
        return $this->hasMany(ExerciseAttempt::class, 'cycle_id');
    }

    public function certificates()
    {
        return $this->hasMany(Certificate::class, 'cycle_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
