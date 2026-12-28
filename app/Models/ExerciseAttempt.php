<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExerciseAttempt extends Model
{
    protected $fillable = [
        'exercise_id', 'user_id', 'answers', 'question_order', 'score', 'max_score', 'status', 'needs_manual_grading',
        'feedback', 'graded_by', 'started_at', 'submitted_at', 'graded_at',
    ];

    protected function casts(): array
    {
        return ['answers' => 'array', 'question_order' => 'array', 'needs_manual_grading' => 'boolean', 'started_at' => 'datetime', 'submitted_at' => 'datetime', 'graded_at' => 'datetime'];
    }

    public function exercise()
    {
        return $this->belongsTo(Exercise::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function grader()
    {
        return $this->belongsTo(User::class, 'graded_by');
    }
}
