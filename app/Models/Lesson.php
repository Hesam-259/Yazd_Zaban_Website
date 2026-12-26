<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Lesson extends Model
{
    protected $fillable = [
        'course_id', 'chapter_id', 'title', 'slug', 'type', 'content', 'media_url', 'attachment_path',
        'duration_minutes', 'position', 'is_free_preview', 'downloadable', 'objectives',
    ];

    protected function casts(): array
    {
        return ['is_free_preview' => 'boolean', 'downloadable' => 'boolean'];
    }

    public const TYPES = ['video', 'audio', 'text', 'pdf'];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function chapter()
    {
        return $this->belongsTo(Chapter::class);
    }

    public function exercises()
    {
        return $this->hasMany(Exercise::class);
    }

    public function progress()
    {
        return $this->hasMany(LessonProgress::class);
    }

    public static function uniqueSlug(int $courseId, string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'lesson';
        $slug = $base;
        $i = 2;
        while (static::where('course_id', $courseId)->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
