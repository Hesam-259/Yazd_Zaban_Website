<?php

namespace App\Http\Controllers\Admin;

use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ArticleController extends CrudController
{
    protected function model(): string
    {
        return Article::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.articles';
    }

    protected function title(): string
    {
        return __('Blog');
    }

    protected function searchable(): array
    {
        return ['title', 'excerpt', 'body'];
    }

    protected function with(): array
    {
        return ['author', 'category'];
    }

    protected function indexFilters(): array
    {
        return ['status' => 'status'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Title'), 'value' => fn ($a) => $a->title],
            ['label' => __('Author'), 'value' => fn ($a) => $a->author?->name ?? '—'],
            ['label' => __('Category'), 'value' => fn ($a) => $a->category?->name() ?? '—'],
            ['label' => __('Status'), 'value' => fn ($a) => __(ucfirst($a->status))],
            ['label' => __('Date'), 'value' => fn ($a) => locale_date($a->published_at, 'Y-m-d H:i')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'title', 'label' => __('Title'), 'type' => 'text', 'required' => true],
            ['name' => 'slug', 'label' => 'Slug (optional)', 'type' => 'text'],
            ['name' => 'author_id', 'label' => __('Author'), 'type' => 'select', 'options' => fn () => User::whereIn('role', ['admin', 'teacher'])->orderBy('name')->pluck('name', 'id')->all()],
            ['name' => 'category_id', 'label' => __('Category'), 'type' => 'select', 'options' => fn () => Category::where('type', 'blog')->pluck('name_fa', 'id')->all()],
            ['name' => 'excerpt', 'label' => 'Excerpt', 'type' => 'textarea'],
            ['name' => 'body', 'label' => __('Description'), 'type' => 'textarea', 'required' => true, 'rows' => 16],
            ['name' => 'cover_image', 'label' => 'Cover image path / URL', 'type' => 'text'],
            ['name' => 'tags', 'label' => __('Tags'), 'type' => 'text', 'hint' => 'comma separated'],
            ['name' => 'reading_minutes', 'label' => 'Reading minutes', 'type' => 'number'],
            ['name' => 'status', 'label' => __('Status'), 'type' => 'select', 'options' => ['draft' => __('Draft'), 'scheduled' => __('Scheduled'), 'published' => __('Published')]],
            ['name' => 'published_at', 'label' => 'Publish date (UTC)', 'type' => 'datetime-local'],
            ['name' => 'is_featured', 'label' => 'Featured', 'type' => 'checkbox'],
            ['name' => 'meta_title', 'label' => 'Meta title', 'type' => 'text'],
            ['name' => 'meta_description', 'label' => 'Meta description', 'type' => 'textarea'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'slug' => ['nullable', 'string', 'max:200', 'regex:/^[a-z0-9-]+$/', Rule::unique('articles', 'slug')->ignore($record?->id)],
            'author_id' => ['nullable', 'exists:users,id'],
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where(fn ($q) => $q->where('type', 'blog'))],
            'excerpt' => ['nullable', 'string', 'max:500'],
            'body' => ['required', 'string', 'max:100000'],
            'cover_image' => ['nullable', 'string', 'max:500'],
            'tags' => ['nullable', 'string', 'max:500'],
            'reading_minutes' => ['nullable', 'integer', 'min:1', 'max:120'],
            'status' => ['required', 'in:draft,scheduled,published'],
            'published_at' => ['nullable', 'date'],
            'is_featured' => ['nullable', 'boolean'],
            'meta_title' => ['nullable', 'string', 'max:200'],
            'meta_description' => ['nullable', 'string', 'max:500'],
        ];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        if (empty($data['slug'])) {
            $data['slug'] = $this->uniqueSlug(Article::class, $data['title'], fn ($s) => $s, $record?->id);
        }
        if ($data['status'] === 'published' && empty($data['published_at'])) {
            $data['published_at'] = now();
        }
        $data['author_id'] = $data['author_id'] ?? auth()->id();
        $data['reading_minutes'] = $data['reading_minutes'] ?? 5;

        return $data;
    }
}
