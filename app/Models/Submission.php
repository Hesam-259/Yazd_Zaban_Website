<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Submission extends Model
{
    protected $fillable = [
        'user_id', 'exercise_id', 'course_id', 'cycle_id', 'type', 'prompt', 'prompt_media_url', 'exercise_version', 'audio_path', 'text_content',
        'status', 'score', 'rubric', 'feedback', 'graded_by', 'graded_at',
    ];

    protected function casts(): array
    {
        return ['rubric' => 'array', 'graded_at' => 'datetime', 'exercise_version' => 'integer'];
    }

    public const RUBRIC = ['task_achievement' => 'Task achievement', 'coherence' => 'Coherence & cohesion', 'lexical' => 'Lexical resource', 'grammar' => 'Grammatical range', 'pronunciation' => 'Pronunciation & fluency'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function exercise()
    {
        return $this->belongsTo(Exercise::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function grader()
    {
        return $this->belongsTo(User::class, 'graded_by');
    }
}
