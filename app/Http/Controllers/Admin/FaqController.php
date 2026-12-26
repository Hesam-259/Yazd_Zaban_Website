<?php

namespace App\Http\Controllers\Admin;

use App\Models\Faq;
use Illuminate\Database\Eloquent\Model;

class FaqController extends CrudController
{
    protected function model(): string
    {
        return Faq::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.faqs';
    }

    protected function title(): string
    {
        return __('FAQ');
    }

    protected function searchable(): array
    {
        return ['question', 'answer'];
    }

    protected function orderBy(): array
    {
        return ['position', 'asc'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Questions'), 'value' => fn ($f) => $f->question],
            ['label' => __('Category'), 'value' => fn ($f) => $f->category ?? '—'],
            ['label' => 'Position', 'value' => fn ($f) => $f->position],
            ['label' => __('Status'), 'value' => fn ($f) => $f->is_published ? __('Published') : __('Draft')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'question', 'label' => __('Questions'), 'type' => 'text', 'required' => true],
            ['name' => 'answer', 'label' => __('Description'), 'type' => 'textarea', 'required' => true],
            ['name' => 'category', 'label' => __('Category'), 'type' => 'text', 'hint' => 'general / discussion / placement'],
            ['name' => 'position', 'label' => 'Position', 'type' => 'number'],
            ['name' => 'is_published', 'label' => __('Published'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'question' => ['required', 'string', 'max:255'],
            'answer' => ['required', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:60'],
            'position' => ['nullable', 'integer', 'min:0'],
            'is_published' => ['nullable', 'boolean'],
        ];
    }
}
