<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Exercise extends Model
{
    protected $fillable = [
        'course_id', 'lesson_id', 'created_by', 'title', 'slug', 'type', 'level', 'difficulty',
        'instructions', 'passage', 'media_url', 'time_limit_minutes', 'randomized', 'is_published', 'content_version',
    ];

    protected function casts(): array
    {
        return ['randomized' => 'boolean', 'is_published' => 'boolean'];
    }

    public const TYPES = [
        'multiple_choice' => 'Multiple choice',
        'fill_blank' => 'Fill in the blank',
        'reading' => 'Reading comprehension',
        'listening' => 'Listening comprehension',
        'grammar' => 'Grammar',
        'vocabulary' => 'Vocabulary',
        'pronunciation' => 'Pronunciation',
        'writing' => 'Writing',
        'speaking' => 'Speaking',
    ];

    public const MANUAL_TYPES = ['essay', 'audio'];

    public function questions()
    {
        return $this->hasMany(Question::class)->orderBy('position')->orderBy('id');
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }

    public function attempts()
    {
        return $this->hasMany(ExerciseAttempt::class);
    }

    public function isAutoGradedType(): bool
    {
        return ! in_array($this->type, ['writing', 'speaking', 'pronunciation'], true);
    }

    public static function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'exercise';
        $slug = $base;
        $i = 2;
        while (static::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
