<?php

namespace App\Http\Controllers\Admin;

use App\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class CategoryController extends CrudController
{
    protected function model(): string
    {
        return Category::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.categories';
    }

    protected function title(): string
    {
        return __('Categories');
    }

    protected function searchable(): array
    {
        return ['name_fa', 'name_en', 'slug'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Title'), 'value' => fn ($c) => $c->name_fa.' / '.$c->name_en],
            ['label' => __('Type'), 'value' => fn ($c) => $c->type],
            ['label' => 'Slug', 'value' => fn ($c) => $c->slug],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'type', 'label' => __('Type'), 'type' => 'select', 'options' => ['course' => __('Courses'), 'blog' => __('Blog'), 'resource' => __('Resources')]],
            ['name' => 'name_fa', 'label' => 'نام فارسی', 'type' => 'text', 'required' => true],
            ['name' => 'name_en', 'label' => 'English name', 'type' => 'text', 'required' => true],
            ['name' => 'slug', 'label' => 'Slug', 'type' => 'text', 'required' => true],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'type' => ['required', 'in:course,blog,resource'],
            'name_fa' => ['required', 'string', 'max:120'],
            'name_en' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/', Rule::unique('categories', 'slug')->ignore($record?->id)],
        ];
    }
}
