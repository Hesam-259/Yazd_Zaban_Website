<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LearningResource extends Model
{
    protected $table = 'resources';

    protected $fillable = [
        'category_id', 'course_id', 'title', 'slug', 'type', 'level', 'summary', 'body', 'file_path', 'media_url',
        'is_free', 'is_published', 'downloads', 'meta_title', 'meta_description',
    ];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    protected function casts(): array
    {
        return ['is_free' => 'boolean', 'is_published' => 'boolean'];
    }

    public const TYPES = [
        'article' => 'Article', 'vocabulary' => 'Vocabulary collection', 'grammar' => 'Grammar explanation',
        'listening' => 'Listening resource', 'reading' => 'Reading resource', 'speaking' => 'Speaking prompt',
        'writing' => 'Writing exercise', 'worksheet' => 'Worksheet', 'pdf' => 'PDF document',
        'audio' => 'Audio resource', 'video' => 'Video resource',
    ];

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function scopePublished($q)
    {
        return $q->where('is_published', true);
    }
}
