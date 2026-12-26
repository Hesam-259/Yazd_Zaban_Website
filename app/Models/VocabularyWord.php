<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VocabularyWord extends Model
{
    protected $fillable = ['deck_id', 'word', 'phonetic', 'meaning_fa', 'definition_en', 'example_en', 'synonyms', 'antonyms', 'audio_url', 'position'];

    public function deck()
    {
        return $this->belongsTo(VocabularyDeck::class, 'deck_id');
    }

    public function userEntries()
    {
        return $this->hasMany(UserVocabulary::class, 'word_id');
    }
}
