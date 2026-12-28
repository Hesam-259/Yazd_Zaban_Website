<?php

namespace App\Http\Controllers\Admin;

use App\Models\VocabularyDeck;
use App\Models\VocabularyWord;
use Illuminate\Database\Eloquent\Model;

class VocabularyWordController extends CrudController
{
    protected function model(): string
    {
        return VocabularyWord::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.vocabulary-words';
    }

    protected function title(): string
    {
        return __('Words');
    }

    protected function searchable(): array
    {
        return ['word', 'meaning_fa', 'definition_en'];
    }

    protected function with(): array
    {
        return ['deck'];
    }

    protected function orderBy(): array
    {
        return ['position', 'asc'];
    }

    protected function indexFilters(): array
    {
        return ['deck_id' => 'deck_id'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Words'), 'value' => fn ($w) => $w->word],
            ['label' => 'Meaning', 'value' => fn ($w) => $w->meaning_fa ?? '—'],
            ['label' => __('Decks'), 'value' => fn ($w) => $w->deck?->title ?? '—'],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'deck_id', 'label' => __('Decks'), 'type' => 'select', 'options' => fn () => VocabularyDeck::orderBy('title')->pluck('title', 'id')->all(), 'required' => true],
            ['name' => 'word', 'label' => __('Words'), 'type' => 'text', 'required' => true],
            ['name' => 'phonetic', 'label' => 'Phonetic', 'type' => 'text'],
            ['name' => 'meaning_fa', 'label' => 'Meaning (Persian)', 'type' => 'text'],
            ['name' => 'definition_en', 'label' => 'Definition (English)', 'type' => 'textarea'],
            ['name' => 'example_en', 'label' => 'Example (English)', 'type' => 'textarea'],
            ['name' => 'synonyms', 'label' => 'Synonyms', 'type' => 'text'],
            ['name' => 'antonyms', 'label' => 'Antonyms', 'type' => 'text'],
            ['name' => 'audio_url', 'label' => 'Pronunciation audio URL', 'type' => 'text'],
            ['name' => 'position', 'label' => 'Position', 'type' => 'number'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'deck_id' => ['required', 'exists:vocabulary_decks,id'],
            'word' => ['required', 'string', 'max:120'],
            'phonetic' => ['nullable', 'string', 'max:120'],
            'meaning_fa' => ['nullable', 'string', 'max:255'],
            'definition_en' => ['nullable', 'string', 'max:2000'],
            'example_en' => ['nullable', 'string', 'max:2000'],
            'synonyms' => ['nullable', 'string', 'max:255'],
            'antonyms' => ['nullable', 'string', 'max:255'],
            'audio_url' => ['nullable', 'url:http,https', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
