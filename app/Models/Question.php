<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    protected $fillable = ['exercise_id', 'type', 'question', 'image_path', 'audio_url', 'options', 'correct_answer', 'explanation', 'points', 'position'];

    protected function casts(): array
    {
        return ['options' => 'array'];
    }

    public const TYPES = ['multiple_choice', 'fill_blank', 'true_false', 'essay', 'audio'];

    public function exercise()
    {
        return $this->belongsTo(Exercise::class);
    }

    public function isObjective(): bool
    {
        return in_array($this->type, ['multiple_choice', 'fill_blank', 'true_false'], true);
    }
}
