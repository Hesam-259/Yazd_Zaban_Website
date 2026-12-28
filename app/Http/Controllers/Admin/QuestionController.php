<?php

namespace App\Http\Controllers\Admin;

use App\Models\Exercise;
use App\Models\Question;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class QuestionController extends CrudController
{
    protected function model(): string
    {
        return Question::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.questions';
    }

    protected function title(): string
    {
        return __('Questions');
    }

    protected function with(): array
    {
        return ['exercise'];
    }

    protected function orderBy(): array
    {
        return ['position', 'asc'];
    }

    protected function indexFilters(): array
    {
        return ['exercise_id' => 'exercise_id'];
    }

    public function index(Request $request)
    {
        $exercise = $request->filled('exercise_id') ? Exercise::find($request->integer('exercise_id')) : null;
        $view = parent::index($request);
        if ($view instanceof View) {
            $view->with('backRoute', $exercise ? route('admin.exercises.edit', $exercise->id) : null);
        }

        return $view;
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Questions'), 'value' => fn ($q) => Str::limit($q->question, 90)],
            ['label' => __('Type'), 'value' => fn ($q) => $q->type],
            ['label' => __('Exercises'), 'value' => fn ($q) => $q->exercise?->title ?? '—'],
            ['label' => 'Points', 'value' => fn ($q) => $q->points],
            ['label' => 'Position', 'value' => fn ($q) => $q->position],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'exercise_id', 'label' => __('Exercises'), 'type' => 'select', 'options' => fn () => Exercise::orderBy('title')->pluck('title', 'id')->all(), 'required' => true],
            ['name' => 'type', 'label' => __('Type'), 'type' => 'select', 'options' => array_combine(Question::TYPES, Question::TYPES)],
            ['name' => 'question', 'label' => __('Questions'), 'type' => 'textarea', 'required' => true],
            ['name' => 'options', 'label' => 'Options (one per line, for multiple choice)', 'type' => 'textarea',
                'from_model' => fn ($v) => implode("\n", (array) ($v ?? [])),
                'to_model' => fn ($v) => array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $v))))],
            ['name' => 'correct_answer', 'label' => 'Correct answer (use | for alternatives in fill-in-the-blank)', 'type' => 'text'],
            ['name' => 'image_path', 'label' => 'Image path / URL', 'type' => 'text'],
            ['name' => 'audio_url', 'label' => 'Audio URL', 'type' => 'text'],
            ['name' => 'explanation', 'label' => __('Explanation'), 'type' => 'textarea'],
            ['name' => 'points', 'label' => 'Points', 'type' => 'number'],
            ['name' => 'position', 'label' => 'Position', 'type' => 'number'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'exercise_id' => ['required', 'exists:exercises,id'],
            'type' => ['required', 'in:'.implode(',', Question::TYPES)],
            'question' => ['required', 'string', 'max:5000'],
            'options' => ['nullable', 'string', 'max:5000'],
            'correct_answer' => ['nullable', 'string', 'max:2000'],
            'image_path' => ['nullable', 'string', 'max:500', 'regex:/^(https?:\/\/|\/(?!\/))[^\s]+$/'],
            'audio_url' => ['nullable', 'url:http,https', 'max:500'],
            'explanation' => ['nullable', 'string', 'max:3000'],
            'points' => ['nullable', 'integer', 'min:1', 'max:100'],
            'position' => ['nullable', 'integer', 'min:0'],
        ];
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        $data['points'] = $data['points'] ?? 1;
        if ($request->filled('exercise_id')) {
            $data['exercise_id'] = $request->integer('exercise_id');
        }

        return $data;
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->exercise && $record->exercise->attempts()->exists()) {
            throw new \RuntimeException(__('This question belongs to an exercise with learner attempts and cannot be deleted.'));
        }
    }
}
