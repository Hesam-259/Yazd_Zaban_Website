<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Course extends Model
{
    protected $fillable = [
        'category_id', 'teacher_id', 'created_by', 'title', 'slug', 'subtitle', 'description', 'level',
        'price', 'sale_price', 'thumbnail', 'objectives', 'prerequisites', 'duration_minutes', 'is_featured',
        'status', 'completion_min_watch_percent', 'completion_require_exercises', 'certificate_enabled',
    ];

    protected function casts(): array
    {
        return [
            'objectives' => 'array',
            'is_featured' => 'boolean',
            'completion_require_exercises' => 'boolean',
            'certificate_enabled' => 'boolean',
            'price' => 'integer',
            'sale_price' => 'integer',
        ];
    }

    public const LEVELS = ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'];

    public const PUBLISHED_LEVELS = ['B1', 'B2', 'C1', 'C2'];

    public const STATUSES = ['draft', 'published', 'archived'];

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function chapters()
    {
        return $this->hasMany(Chapter::class)->orderBy('position')->orderBy('id');
    }

    public function lessons()
    {
        return $this->hasMany(Lesson::class)->orderBy('position')->orderBy('id');
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function exercises()
    {
        return $this->hasMany(Exercise::class);
    }

    public function isFree(): bool
    {
        return $this->finalPrice() === 0;
    }

    public function finalPrice(): int
    {
        return $this->sale_price !== null && $this->sale_price < $this->price ? (int) $this->sale_price : (int) $this->price;
    }

    public function discountPercent(): int
    {
        if ($this->price > 0 && $this->finalPrice() < $this->price) {
            return (int) round(100 - ($this->finalPrice() / $this->price * 100));
        }

        return 0;
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    public function scopePublished($q)
    {
        return $q->where('status', 'published');
    }

    public function scopeLevel($q, ?string $level)
    {
        return $level ? $q->where('level', $level) : $q;
    }

    public function approvedReviews()
    {
        return $this->reviews()->where('status', 'approved');
    }

    public function averageRating(): ?float
    {
        $avg = $this->approvedReviews()->avg('rating');

        return $avg === null ? null : round((float) $avg, 1);
    }

    public function reviewsCount(): int
    {
        return $this->approvedReviews()->count();
    }
}
