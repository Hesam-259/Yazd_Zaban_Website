<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VocabularyReview extends Model
{
    protected $fillable = ['user_id', 'user_vocabulary_id', 'result', 'reviewed_at'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }
}
