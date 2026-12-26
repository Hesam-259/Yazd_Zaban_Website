<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VocabularyDeck extends Model
{
    protected $fillable = ['created_by', 'title', 'slug', 'description', 'level', 'category', 'is_public'];

    protected function casts(): array
    {
        return ['is_public' => 'boolean'];
    }

    public function words()
    {
        return $this->hasMany(VocabularyWord::class, 'deck_id')->orderBy('position')->orderBy('id');
    }
}
