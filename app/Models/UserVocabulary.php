<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserVocabulary extends Model
{
    protected $table = 'user_vocabulary';

    protected $fillable = ['user_id', 'word_id', 'status', 'box', 'interval_days', 'due_at', 'last_reviewed_at', 'correct_count', 'wrong_count'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'last_reviewed_at' => 'datetime'];
    }

    public function word()
    {
        return $this->belongsTo(VocabularyWord::class, 'word_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reviews()
    {
        return $this->hasMany(VocabularyReview::class);
    }
}
