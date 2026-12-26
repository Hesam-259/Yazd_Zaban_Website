<?php

namespace App\Http\Controllers\Admin;

use App\Models\HomepageSection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class HomepageSectionController extends CrudController
{
    protected function model(): string
    {
        return HomepageSection::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.homepage-sections';
    }

    protected function title(): string
    {
        return __('Homepage sections');
    }

    protected function orderBy(): array
    {
        return ['position', 'asc'];
    }

    protected function columns(): array
    {
        return [
            ['label' => 'Key', 'value' => fn ($s) => $s->key],
            ['label' => __('Title'), 'value' => fn ($s) => $s->title ?? '—'],
            ['label' => 'Position', 'value' => fn ($s) => $s->position],
            ['label' => __('Status'), 'value' => fn ($s) => $s->is_visible ? __('Published') : __('Draft')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'key', 'label' => 'Key', 'type' => 'text', 'required' => true, 'hint' => 'hero, paths, discussion, method, classes, resources, articles, faq, newsletter'],
            ['name' => 'title', 'label' => __('Title'), 'type' => 'text'],
            ['name' => 'subtitle', 'label' => 'Subtitle', 'type' => 'text'],
            ['name' => 'body', 'label' => __('Description'), 'type' => 'textarea'],
            ['name' => 'image', 'label' => 'Image path / URL', 'type' => 'text'],
            ['name' => 'link_label', 'label' => 'Link label', 'type' => 'text'],
            ['name' => 'link_url', 'label' => 'Link URL', 'type' => 'text'],
            ['name' => 'position', 'label' => 'Position', 'type' => 'number'],
            ['name' => 'is_visible', 'label' => __('Published'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'key' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_-]+$/', Rule::unique('homepage_sections', 'key')->ignore($record?->id)],
            'title' => ['nullable', 'string', 'max:255'],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:3000'],
            'image' => ['nullable', 'string', 'max:500'],
            'link_label' => ['nullable', 'string', 'max:120'],
            'link_url' => ['nullable', 'string', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0'],
            'is_visible' => ['nullable', 'boolean'],
        ];
    }
}
