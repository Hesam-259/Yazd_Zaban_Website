<?php

namespace App\Http\Controllers\Admin;

use App\Models\Category;
use App\Models\Course;
use App\Models\LearningResource;
use App\Services\ProtectedFilePrivatizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LearningResourceController extends CrudController
{
    protected function model(): string
    {
        return LearningResource::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.resources';
    }

    protected function title(): string
    {
        return __('Resources');
    }

    protected function searchable(): array
    {
        return ['title', 'summary', 'body'];
    }

    protected function indexFilters(): array
    {
        return ['type' => 'type', 'level' => 'level'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Title'), 'value' => fn ($r) => $r->title],
            ['label' => __('Type'), 'value' => fn ($r) => LearningResource::TYPES[$r->type] ?? $r->type],
            ['label' => __('Level'), 'value' => fn ($r) => $r->level ?? '—'],
            ['label' => __('Status'), 'value' => fn ($r) => $r->is_published ? __('Published') : __('Draft')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'title', 'label' => __('Title'), 'type' => 'text', 'required' => true],
            ['name' => 'slug', 'label' => 'Slug (optional)', 'type' => 'text'],
            ['name' => 'type', 'label' => __('Type'), 'type' => 'select', 'options' => LearningResource::TYPES],
            ['name' => 'level', 'label' => __('Level'), 'type' => 'select', 'options' => ['' => '—'] + array_combine(config('yazd.levels'), config('yazd.levels'))],
            ['name' => 'category_id', 'label' => __('Category'), 'type' => 'select', 'options' => fn () => Category::where('type', 'resource')->pluck('name_fa', 'id')->all()],
            ['name' => 'course_id', 'label' => __('Course'), 'type' => 'select', 'options' => fn () => ['' => '—'] + Course::orderBy('title')->pluck('title', 'id')->all(), 'hint' => 'Required for paid learner access. Paid resources without a course are admin-only.'],
            ['name' => 'summary', 'label' => 'Summary', 'type' => 'textarea'],
            ['name' => 'body', 'label' => __('Description'), 'type' => 'textarea', 'rows' => 12],
            ['name' => 'file_path', 'label' => 'Private storage path (e.g. media/paid/guide.pdf)', 'type' => 'text'],
            ['name' => 'media_url', 'label' => 'Media URL', 'type' => 'text'],
            ['name' => 'is_free', 'label' => __('Free'), 'type' => 'checkbox'],
            ['name' => 'is_published', 'label' => __('Published'), 'type' => 'checkbox'],
            ['name' => 'meta_title', 'label' => 'Meta title', 'type' => 'text'],
            ['name' => 'meta_description', 'label' => 'Meta description', 'type' => 'textarea'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'slug' => ['nullable', 'string', 'max:200', 'regex:/^[a-z0-9-]+$/', Rule::unique('resources', 'slug')->ignore($record?->id)],
            'type' => ['required', 'in:'.implode(',', array_keys(LearningResource::TYPES))],
            'level' => ['nullable', 'in:'.implode(',', config('yazd.levels'))],
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where(fn ($q) => $q->where('type', 'resource'))],
            'course_id' => ['nullable', 'exists:courses,id'],
            'summary' => ['nullable', 'string', 'max:1000'],
            'body' => ['nullable', 'string', 'max:100000'],
            'file_path' => ['nullable', 'string', 'max:500', 'regex:/^(?!\/)(?!.*\.\.)[A-Za-z0-9_.\/-]+$/'],
            'media_url' => ['nullable', 'url:http,https', 'max:500', function ($attribute, $value, $fail) {
                if ($value && ! request()->boolean('is_free')) {
                    $fail(__('External URLs are public and cannot protect paid resource media. Upload it to private storage.'));
                }
            }],
            'is_free' => ['nullable', 'boolean'],
            'is_published' => ['nullable', 'boolean'],
            'meta_title' => ['nullable', 'string', 'max:200'],
            'meta_description' => ['nullable', 'string', 'max:500'],
        ];
    }

    protected function lockForWrite(array $data, ?Model $record): void
    {
        $ids = [];
        foreach ([$record?->course_id, $data['course_id'] ?? null] as $id) {
            if ($id) {
                $ids[] = (int) $id;
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);
        if ($ids) {
            Course::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        }
    }

    protected function afterSave(Model $record, bool $created): void
    {
        if ($record->is_free) {
            return;
        }

        $privatizer = app(ProtectedFilePrivatizer::class);
        foreach (['file_path', 'media_url'] as $field) {
            $path = $record->{$field};
            if (! $path) {
                continue;
            }
            DB::afterCommit(function () use ($privatizer, $path, $record, $field) {
                $privatizer->removePublicIfUnreferenced((string) $path, [
                    'table' => 'resources',
                    'id' => (int) $record->id,
                    'field' => $field,
                ]);
            });
        }
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        if (empty($data['slug'])) {
            $data['slug'] = $this->uniqueSlug(LearningResource::class, $data['title'], fn ($s) => $s, $record?->id);
        }
        if (empty($data['course_id'])) {
            $data['course_id'] = null;
        }
        if (empty($data['is_free'])) {
            $privatizer = app(ProtectedFilePrivatizer::class);
            $excluding = ['table' => 'resources', 'id' => (int) ($record?->id ?? 0)];
            foreach (['file_path', 'media_url'] as $field) {
                if (! empty($data[$field])) {
                    $result = $privatizer->stageReference((string) $data[$field]);
                    if (! $result['ok']) {
                        throw ValidationException::withMessages([$field => $result['message']]);
                    }
                    $data[$field] = $result['path'];
                }
            }
        }

        return $data;
    }
}
