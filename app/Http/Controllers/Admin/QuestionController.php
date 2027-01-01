<?php

namespace App\Http\Controllers\Admin;

use App\Models\Course;
use App\Models\Exercise;
use App\Models\Question;
use App\Services\ProtectedFilePrivatizer;
use App\Support\QuestionValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
            'image_path' => ['nullable', 'string', 'max:500', function ($attribute, $value, $fail) {
                if (! is_string($value) || str_contains($value, '..') || ! preg_match('#^(https?://|/|[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$)#', $value)) {
                    $fail('Invalid media reference.');
                }
            }],
            'audio_url' => ['nullable', 'string', 'max:500', function ($attribute, $value, $fail) {
                if (! is_string($value) || str_contains($value, '..') || ! preg_match('#^(https?://|/|[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$)#', $value)) {
                    $fail('Invalid media reference.');
                }
            }],
            'explanation' => ['nullable', 'string', 'max:3000'],
            'points' => ['nullable', 'integer', 'min:1', 'max:100'],
            'position' => ['nullable', 'integer', 'min:0'],
        ];
    }

    protected function lockForWrite(array $data, ?Model $record): void
    {
        $exerciseIds = array_values(array_unique(array_filter([
            (int) ($record?->exercise_id ?? 0),
            (int) ($data['exercise_id'] ?? 0),
        ])));
        if (! $exerciseIds) {
            return;
        }
        $courseMap = Exercise::query()->whereIn('id', $exerciseIds)->pluck('course_id', 'id');
        $courseIds = $courseMap->filter()->map(fn ($v) => (int) $v)->unique()->sort()->values();
        if ($courseIds->isNotEmpty()) {
            Course::query()->whereIn('id', $courseIds)->orderBy('id')->lockForUpdate()->get();
        }

        // Lock parent exercises after their courses, matching the exercise CRUD lock order.
        $lockedExercises = Exercise::query()->whereIn('id', $exerciseIds)->orderBy('id')->lockForUpdate()->get(['id', 'course_id'])->keyBy('id');
        foreach ($courseMap as $exerciseId => $courseId) {
            if ((int) ($lockedExercises->get($exerciseId)?->course_id ?? 0) !== (int) ($courseId ?? 0)) {
                throw new \RuntimeException(__('The exercise changed while this question was being saved. Reload and try again.'));
            }
        }
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        $data['points'] = $data['points'] ?? 1;
        if ($request->filled('exercise_id')) {
            $data['exercise_id'] = $request->integer('exercise_id');
        }
        $type = $data['type'] ?? 'multiple_choice';
        $options = $data['options'] ?? [];
        if (is_string($options)) {
            $options = preg_split('/\r\n|\r|\n/', $options);
        }
        $options = array_values(array_filter(array_map(fn ($o) => trim((string) $o), (array) $options), fn ($o) => $o !== ''));
        $correct = trim((string) ($data['correct_answer'] ?? ''));
        if ($type === 'multiple_choice') {
            $data['options'] = $options;
            $data['correct_answer'] = $correct;
        } elseif ($type === 'true_false') {
            $data['options'] = ['True', 'False'];
            $data['correct_answer'] = QuestionValidator::normalizeTrueFalse($correct) ?? $correct;
        } elseif ($type === 'fill_blank') {
            $data['options'] = [];
            $data['correct_answer'] = implode('|', QuestionValidator::alternatives($correct));
        } else {
            $data['options'] = [];
            $data['correct_answer'] = null;
        }
        $errors = QuestionValidator::errors($data);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $exercise = Exercise::query()->with('course')->find($data['exercise_id'] ?? null);
        if ($exercise && $exercise->course && (int) $exercise->course->finalPrice() > 0) {
            foreach (['image_path', 'audio_url'] as $field) {
                if (! empty($data[$field])) {
                    $result = app(ProtectedFilePrivatizer::class)->stageReference((string) $data[$field]);
                    if (! $result['ok']) {
                        throw ValidationException::withMessages([$field => $result['message']]);
                    }
                    $data[$field] = $result['path'];
                }
            }
        }

        return $data;
    }

    protected function afterSave(Model $record, bool $created): void
    {
        $exercise = Exercise::query()->with('course')->find($record->exercise_id);
        if (! $exercise?->course || (int) $exercise->course->finalPrice() <= 0) {
            return;
        }

        foreach (['image_path', 'audio_url'] as $field) {
            $path = $record->{$field};
            if (! $path) {
                continue;
            }
            DB::afterCommit(function () use ($path, $record, $field) {
                app(ProtectedFilePrivatizer::class)->removePublicIfUnreferenced((string) $path, [
                    'table' => 'questions',
                    'id' => (int) $record->id,
                    'field' => $field,
                ]);
            });
        }
    }

    private ?int $moveSourceExerciseId = null;

    protected function beforeUpdate(Model $record, array $data): array
    {
        $target = (int) ($data['exercise_id'] ?? $record->exercise_id);
        if ($target !== (int) $record->exercise_id) {
            $sourceHasAttempts = $record->exercise?->attempts()->exists() ?? false;
            $targetHasAttempts = Exercise::query()->whereKey($target)->first()?->attempts()->exists() ?? false;
            if ($sourceHasAttempts || $targetHasAttempts) {
                throw new \RuntimeException(__('Questions of an exercise with learner attempts cannot be moved to another exercise.'));
            }
            $this->moveSourceExerciseId = (int) $record->exercise_id;
        }

        return $data;
    }

    protected function afterSave(Model $record, bool $created): void
    {
        Exercise::query()->whereKey($record->exercise_id)->increment('content_version');
        if (! $created && $this->moveSourceExerciseId && $this->moveSourceExerciseId !== (int) $record->exercise_id) {
            Exercise::query()->whereKey($this->moveSourceExerciseId)->increment('content_version');
        }
        $this->moveSourceExerciseId = null;
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->exercise && $record->exercise->attempts()->exists()) {
            throw new \RuntimeException(__('This question belongs to an exercise with learner attempts and cannot be deleted.'));
        }
    }
}
