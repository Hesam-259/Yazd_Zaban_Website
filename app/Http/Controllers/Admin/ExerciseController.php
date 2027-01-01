<?php

namespace App\Http\Controllers\Admin;

use App\Models\Course;
use App\Models\EnrollmentCycle;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\Submission;
use App\Services\ProtectedFilePrivatizer;
use App\Support\QuestionValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExerciseController extends CrudController
{
    protected function model(): string
    {
        return Exercise::class;
    }

    protected function routePrefix(): string
    {
        return 'admin.exercises';
    }

    protected function title(): string
    {
        return __('Exercises');
    }

    protected function searchable(): array
    {
        return ['title', 'instructions'];
    }

    protected function with(): array
    {
        return ['course'];
    }

    protected function withCount(): array
    {
        return ['questions'];
    }

    protected function indexFilters(): array
    {
        return ['type' => 'type', 'level' => 'level'];
    }

    protected function columns(): array
    {
        return [
            ['label' => __('Title'), 'value' => fn ($e) => $e->title],
            ['label' => __('Type'), 'value' => fn ($e) => Exercise::TYPES[$e->type] ?? $e->type],
            ['label' => __('Level'), 'value' => fn ($e) => $e->level],
            ['label' => __('Questions'), 'value' => fn ($e) => $e->questions_count ?? $e->questions()->count()],
            ['label' => __('Status'), 'value' => fn ($e) => $e->is_published ? __('Published') : __('Draft')],
        ];
    }

    protected function fields(): array
    {
        return [
            ['name' => 'title', 'label' => __('Title'), 'type' => 'text', 'required' => true],
            ['name' => 'course_id', 'label' => __('Course'), 'type' => 'select', 'options' => fn () => ['' => '—'] + Course::orderBy('title')->pluck('title', 'id')->all()],
            ['name' => 'lesson_id', 'label' => 'Lesson', 'type' => 'select', 'options' => fn () => ['' => '—'] + Lesson::orderBy('title')->pluck('title', 'id')->all()],
            ['name' => 'type', 'label' => __('Type'), 'type' => 'select', 'options' => Exercise::TYPES],
            ['name' => 'level', 'label' => __('Level'), 'type' => 'select', 'options' => array_combine(config('yazd.levels'), config('yazd.levels'))],
            ['name' => 'difficulty', 'label' => 'Difficulty', 'type' => 'select', 'options' => ['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard']],
            ['name' => 'instructions', 'label' => 'Instructions', 'type' => 'textarea'],
            ['name' => 'passage', 'label' => 'Passage / prompt', 'type' => 'textarea', 'rows' => 8],
            ['name' => 'media_url', 'label' => 'Audio / video URL', 'type' => 'text'],
            ['name' => 'time_limit_minutes', 'label' => 'Time limit (minutes)', 'type' => 'number'],
            ['name' => 'randomized', 'label' => 'Randomize questions', 'type' => 'checkbox'],
            ['name' => 'is_published', 'label' => __('Published'), 'type' => 'checkbox'],
        ];
    }

    protected function rules(?Model $record): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'course_id' => ['nullable', 'exists:courses,id'],
            'lesson_id' => ['nullable', 'exists:lessons,id'],
            'type' => ['required', Rule::in(array_keys(Exercise::TYPES))],
            'level' => ['required', 'in:'.implode(',', config('yazd.levels'))],
            'difficulty' => ['required', 'in:easy,medium,hard'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'passage' => ['nullable', 'string', 'max:50000'],
            'media_url' => ['nullable', 'string', 'max:500', function ($attribute, $value, $fail) {
                if (! is_string($value) || str_contains($value, '..') || ! preg_match('#^(https?://|/|[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$)#', $value)) {
                    $fail('Invalid media reference.');
                }
            }],
            'time_limit_minutes' => ['nullable', 'integer', 'min:1', 'max:300'],
            'randomized' => ['nullable', 'boolean'],
            'is_published' => ['nullable', 'boolean'],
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
        if ($record) {
            $locked = Exercise::query()->lockForUpdate()->findOrFail($record->id);
            if ((int) ($locked->course_id ?? 0) !== (int) ($record->course_id ?? 0)) {
                throw new \RuntimeException(__('The exercise changed while it was being saved. Reload and try again.'));
            }
        }
    }

    protected function prepareData(array $data, ?Model $record, Request $request): array
    {
        $courseId = ! empty($data['course_id']) ? (int) $data['course_id'] : null;
        $lessonId = ! empty($data['lesson_id']) ? (int) $data['lesson_id'] : null;
        $data['course_id'] = $courseId;
        $data['lesson_id'] = $lessonId;
        if ($lessonId) {
            $lessonCourseId = Lesson::query()->whereKey($lessonId)->value('course_id');
            if (! $courseId || (int) $lessonCourseId !== $courseId) {
                throw ValidationException::withMessages(['lesson_id' => __('The selected lesson must belong to the selected course.')]);
            }
        }

        $data['slug'] = Exercise::uniqueSlug($data['title'], $record?->id);
        if (! $record) {
            $data['created_by'] = auth()->id();
        }
        $course = $courseId ? Course::query()->find($courseId) : null;
        if ($course && (int) $course->finalPrice() > 0) {
            $privatizer = app(ProtectedFilePrivatizer::class);
            if (! empty($data['media_url'])) {
                $result = $privatizer->stageReference((string) $data['media_url']);
                if (! $result['ok']) {
                    throw ValidationException::withMessages(['media_url' => $result['message']]);
                }
                $data['media_url'] = $result['path'];
            }

            // Moving an exercise into a paid course also protects all existing question media.
            if ($record) {
                $questions = $record->questions()->orderBy('id')->lockForUpdate()->get();
                foreach ($questions as $question) {
                    foreach (['image_path', 'audio_url'] as $field) {
                        if (empty($question->{$field})) {
                            continue;
                        }
                        $result = $privatizer->stageReference((string) $question->{$field});
                        if (! $result['ok']) {
                            throw ValidationException::withMessages([$field => $result['message']]);
                        }
                        if ($result['path'] !== null) {
                            DB::table('questions')->where('id', $question->id)->update([$field => $result['path']]);
                            $path = $result['path'];
                            DB::afterCommit(function () use ($privatizer, $path, $question, $field) {
                                $privatizer->removePublicIfUnreferenced((string) $path, [
                                    'table' => 'questions',
                                    'id' => (int) $question->id,
                                    'field' => $field,
                                ]);
                            });
                        }
                    }
                }
            }
        }

        if (! empty($data['is_published'])) {
            $questions = $record ? $record->questions()->get() : collect();
            if ($questions->isEmpty()) {
                throw ValidationException::withMessages(['is_published' => __('Add at least one valid question before publishing this exercise.')]);
            }
            $manualExercise = in_array($data['type'], ['writing', 'speaking', 'pronunciation'], true);
            $hasManual = false;
            $hasObjective = false;
            foreach ($questions as $question) {
                $errors = QuestionValidator::errors([
                    'type' => $question->type,
                    'question' => $question->question,
                    'options' => $question->options ?? [],
                    'correct_answer' => $question->correct_answer,
                    'points' => $question->points,
                ]);
                if ($errors !== []) {
                    throw ValidationException::withMessages(['is_published' => __('Fix invalid questions before publishing this exercise.')]);
                }
                if (in_array($question->type, ['essay', 'audio'], true)) {
                    $hasManual = true;
                }
                if (in_array($question->type, ['multiple_choice', 'fill_blank', 'true_false'], true)) {
                    $hasObjective = true;
                }
            }
            if ($manualExercise && ! $hasManual) {
                throw ValidationException::withMessages(['is_published' => __('Writing, speaking and pronunciation exercises need at least one essay or audio question before publishing.')]);
            }
            if (! $manualExercise && ! $hasObjective) {
                throw ValidationException::withMessages(['is_published' => __('Auto-graded exercises need at least one objective question before publishing.')]);
            }
        }

        return $data;
    }

    protected function afterSave(Model $record, bool $created): void
    {
        $path = $record->media_url;
        if (! $path || ! $record->course || (int) $record->course->finalPrice() <= 0) {
            return;
        }

        DB::afterCommit(function () use ($path, $record) {
            app(ProtectedFilePrivatizer::class)->removePublicIfUnreferenced((string) $path, [
                'table' => 'exercises',
                'id' => (int) $record->id,
                'field' => 'media_url',
            ]);
        });
    }

    protected function beforeUpdate(Model $record, array $data): array
    {
        $hasHistory = $record->attempts()->exists() || Submission::query()->where('exercise_id', $record->id)->exists();
        if ($hasHistory) {
            $newCourse = array_key_exists('course_id', $data) ? (int) ($data['course_id'] ?: 0) : (int) $record->course_id;
            $newLesson = array_key_exists('lesson_id', $data) ? (int) ($data['lesson_id'] ?: 0) : (int) $record->lesson_id;
            if ($newCourse !== (int) $record->course_id || $newLesson !== (int) $record->lesson_id) {
                throw new \RuntimeException(__('An exercise with learner attempts cannot be moved to another course or lesson.'));
            }
            if (array_key_exists('type', $data) && $data['type'] !== $record->type) {
                throw new \RuntimeException(__('The type of an exercise with learner history cannot be changed.'));
            }
        }

        // Active enrollment cycles require this exercise. Hide or move operations would make
        // the requirement impossible to complete for those learners.
        $requiredByActiveCycle = EnrollmentCycle::query()
            ->where('status', 'active')
            ->whereJsonContains('required_exercise_ids', (int) $record->id)
            ->exists();
        if ($requiredByActiveCycle) {
            if (array_key_exists('is_published', $data) && ! $data['is_published']) {
                throw new \RuntimeException(__('This exercise is required by an active enrollment cycle and cannot be unpublished.'));
            }
            $newCourse = array_key_exists('course_id', $data) ? (int) ($data['course_id'] ?: 0) : (int) $record->course_id;
            $newLesson = array_key_exists('lesson_id', $data) ? (int) ($data['lesson_id'] ?: 0) : (int) $record->lesson_id;
            if ($newCourse !== (int) $record->course_id || $newLesson !== (int) $record->lesson_id) {
                throw new \RuntimeException(__('This exercise is required by an active enrollment cycle and cannot be moved.'));
            }
            if (array_key_exists('type', $data) && $data['type'] !== $record->type) {
                throw new \RuntimeException(__('This exercise is required by an active enrollment cycle and its type cannot be changed.'));
            }
        }
        $data['content_version'] = ((int) ($record->content_version ?: 1)) + 1;
        unset($data['created_by']);

        return $data;
    }

    protected function beforeDelete(Model $record): void
    {
        $requiredByActiveCycle = EnrollmentCycle::query()
            ->where('status', 'active')
            ->whereJsonContains('required_exercise_ids', (int) $record->id)
            ->exists();
        if ($requiredByActiveCycle) {
            throw new \RuntimeException(__('This exercise is required by an active enrollment cycle and cannot be deleted.'));
        }
        if ($record->attempts()->exists() || Submission::query()->where('exercise_id', $record->id)->exists()) {
            throw new \RuntimeException(__('This exercise has learner attempts or submissions and cannot be deleted.'));
        }
    }
}
