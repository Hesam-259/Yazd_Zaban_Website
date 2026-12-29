<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EnrollmentCycle extends Model
{
    protected $fillable = [
        'enrollment_id', 'user_id', 'course_id', 'source', 'status', 'started_at', 'completed_at', 'ended_at', 'order_id',
        'curriculum_version', 'required_lesson_ids', 'required_exercise_ids', 'completion_policy',
        'completion_min_watch_percent', 'completion_require_exercises',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime', 'completed_at' => 'datetime', 'ended_at' => 'datetime',
            'required_lesson_ids' => 'array', 'required_exercise_ids' => 'array', 'completion_policy' => 'array',
            'completion_require_exercises' => 'boolean',
        ];
    }

    /** @return int[] */
    public function requiredLessonIds(): array
    {
        if (is_array($this->required_lesson_ids)) {
            return array_map('intval', $this->required_lesson_ids);
        }

        return array_map('intval', $this->required_lesson_ids ? json_decode($this->required_lesson_ids, true) : []);
    }

    /** @return int[] */
    public function requiredExerciseIds(): array
    {
        if (is_array($this->required_exercise_ids)) {
            return array_map('intval', $this->required_exercise_ids);
        }

        return array_map('intval', $this->required_exercise_ids ? json_decode($this->required_exercise_ids, true) : []);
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
