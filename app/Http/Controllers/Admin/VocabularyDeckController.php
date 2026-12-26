<?php

namespace App\Http\Controllers\Admin;

use App\Models\VocabularyDeck;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VocabularyDeckController extends CrudController
{
    protected function model(): string
    {
        return VocabularyDeck::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.vocabulary-decks';
    }

    protected function title(): string
    {
        return __('Vocabulary');
    }

    protected function searchable(): array
    {
        return ['title', 'description'];
    }

    protected function withCount(): array
    {
        return ['words'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Title'), 'value' => fn ($d) => $d->title],
            ['label' => __('Level'), 'value' => fn ($d) => $d->level],
            ['label' => __('Words'), 'value' => fn ($d) => $d->words_count ?? $d->words()->count()],
            ['label' => __('Status'), 'value' => fn ($d) => $d->is_public ? __('Published') : __('Draft')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'title', 'label' => __('Title'), 'type' => 'text', 'required' => true],
            ['name' => 'slug', 'label' => 'Slug (optional)', 'type' => 'text'],
            ['name' => 'level', 'label' => __('Level'), 'type' => 'select', 'options' => array_combine(config('yazd.levels'), config('yazd.levels'))],
            ['name' => 'category', 'label' => __('Category'), 'type' => 'text'],
            ['name' => 'description', 'label' => __('Description'), 'type' => 'textarea'],
            ['name' => 'is_public', 'label' => __('Published'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'slug' => ['nullable', 'string', 'max:200', 'regex:/^[a-z0-9-]+$/', Rule::unique('vocabulary_decks', 'slug')->ignore($record?->id)],
            'level' => ['required', 'in:'.implode(',', config('yazd.levels'))],
            'category' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_public' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        if (empty($data['slug'])) {
            $data['slug'] = $this->uniqueSlug(VocabularyDeck::class, $data['title'], fn ($s) => $s, $record?->id);
        }
        $data['created_by'] = $data['created_by'] ?? auth()->id();

        return $data;
    }
}
