<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LessonProgress extends Model
{
    protected $fillable = ['user_id', 'lesson_id', 'course_id', 'cycle_id', 'watched_seconds', 'last_position_seconds', 'completed_at', 'last_activity_at'];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime', 'last_activity_at' => 'datetime'];
    }

    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function cycle()
    {
        return $this->belongsTo(EnrollmentCycle::class, 'cycle_id');
    }
}
