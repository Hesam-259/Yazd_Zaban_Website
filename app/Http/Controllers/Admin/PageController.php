<?php

namespace App\Http\Controllers\Admin;

use App\Models\Page;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class PageController extends CrudController
{
    protected function model(): string
    {
        return Page::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.pages';
    }

    protected function title(): string
    {
        return __('Pages');
    }

    protected function searchable(): array
    {
        return ['title', 'slug', 'body'];
    }

    protected function orderBy(): array
    {
        return ['position', 'asc'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Title'), 'value' => fn ($p) => $p->title],
            ['label' => 'Slug', 'value' => fn ($p) => $p->slug],
            ['label' => 'Footer', 'value' => fn ($p) => $p->show_in_footer ? '✓' : '—'],
            ['label' => __('Status'), 'value' => fn ($p) => $p->is_published ? __('Published') : __('Draft')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'title', 'label' => __('Title'), 'type' => 'text', 'required' => true],
            ['name' => 'slug', 'label' => 'Slug', 'type' => 'text', 'required' => true, 'hint' => 'about, privacy, terms, refund-policy, educational-policy'],
            ['name' => 'body', 'label' => __('Description'), 'type' => 'textarea', 'required' => true, 'rows' => 14],
            ['name' => 'meta_title', 'label' => 'Meta title', 'type' => 'text'],
            ['name' => 'meta_description', 'label' => 'Meta description', 'type' => 'textarea'],
            ['name' => 'position', 'label' => 'Position', 'type' => 'number'],
            ['name' => 'is_published', 'label' => __('Published'), 'type' => 'checkbox'],
            ['name' => 'show_in_footer', 'label' => 'Show in footer', 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9-]+$/', Rule::unique('pages', 'slug')->ignore($record?->id)],
            'body' => ['required', 'string', 'max:100000'],
            'meta_title' => ['nullable', 'string', 'max:200'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0'],
            'is_published' => ['nullable', 'boolean'],
            'show_in_footer' => ['nullable', 'boolean'],
        ];
    }
}
