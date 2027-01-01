<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Certificate;
use App\Models\Chapter;
use App\Models\Course;
use App\Models\EnrollmentCycle;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\LearningResource;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Submission;
use App\Models\User;
use App\Services\AuditService;
use App\Services\ProtectedFilePrivatizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CourseController extends Controller
{
    public function index(Request $request)
    {
        $query = Course::query()->with(['teacher', 'category'])->withCount(['enrollments as students_count' => fn ($q) => $q->where('status', 'active')]);
        if ($q = trim((string) $request->input('q'))) {
            $query->where('title', 'like', "%{$q}%");
        }
        if (in_array($request->input('status'), Course::STATUSES, true)) {
            $query->where('status', $request->input('status'));
        }

        return view('admin.courses.index', ['courses' => $query->latest()->paginate(15)->withQueryString()]);
    }

    private function formData(): array
    {
        return [
            'teachers' => User::where('role', 'teacher')->orderBy('name')->get(),
            'categories' => Category::where('type', 'course')->orderBy('name_en')->get(),
            'levels' => Course::LEVELS,
            'statuses' => Course::STATUSES,
        ];
    }

    public function create()
    {
        return view('admin.courses.form', ['course' => null] + $this->formData());
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $data['created_by'] = $request->user()->id;
        $course = Course::create($data);
        AuditService::log('admin.courses.create', $course);

        return redirect()->route('admin.courses.content', $course)->with('status', __('Saved.'));
    }

    public function edit(Course $course)
    {
        return view('admin.courses.form', ['course' => $course] + $this->formData());
    }

    public function update(Request $request, Course $course)
    {
        $data = $this->validated($request, $course);
        $salePrice = $data['sale_price'] ?? null;
        $nextFinalPrice = $salePrice !== null && (int) $salePrice < (int) $data['price']
            ? (int) $salePrice
            : (int) $data['price'];
        $becomesPaid = (int) $course->finalPrice() <= 0 && $nextFinalPrice > 0;
        if (! $becomesPaid) {
            $course->update($data);
            AuditService::log('admin.courses.update', $course);

            return redirect()->route('admin.courses.index')->with('status', __('Saved.'));
        }

        $stagedPaths = [];
        $removedPublicPaths = [];
        try {
            DB::transaction(function () use ($course, $data, $nextFinalPrice, &$stagedPaths, &$removedPublicPaths) {
                $locked = Course::query()->lockForUpdate()->findOrFail($course->id);
                $actuallyBecomesPaid = (int) $locked->finalPrice() <= 0 && $nextFinalPrice > 0;
                if (! $actuallyBecomesPaid) {
                    $locked->update($data);

                    return;
                }

                $this->protectExistingCourseContent($locked, $stagedPaths);
                $locked->update($data);

                // Public copies are removed only after every private copy is verified and
                // every database reference is updated inside this transaction.
                $public = Storage::disk('public');
                foreach (array_unique($stagedPaths) as $path) {
                    $hadPublicCopy = $public->exists($path);
                    if (! app(ProtectedFilePrivatizer::class)->removePublicIfUnreferenced($path)) {
                        throw ValidationException::withMessages(['price' => __('Could not remove an old public media copy.')]);
                    }
                    if ($hadPublicCopy && ! $public->exists($path)) {
                        $removedPublicPaths[] = $path;
                    }
                }
                AuditService::log('admin.courses.update', $locked, ['became_paid' => true]);
            });
        } catch (\Throwable $e) {
            // Filesystem deletes cannot roll back. Restore public copies so a failed
            // conversion leaves the course usable and retryable.
            $privatizer = app(ProtectedFilePrivatizer::class);
            foreach (array_unique($removedPublicPaths) as $path) {
                $privatizer->restorePublicCopy($path);
            }
            if ($e instanceof ValidationException) {
                throw $e;
            }
            throw ValidationException::withMessages(['price' => __('Could not protect course media. No changes were saved.')]);
        }

        return redirect()->route('admin.courses.index')->with('status', __('Saved.'));
    }

    /**
     * Stage all non-preview course media to private storage while holding the course lock.
     * No public file is deleted and no database row is changed until every copy verifies.
     *
     * @param  array<int, string>  $stagedPaths
     */
    private function protectExistingCourseContent(Course $course, array &$stagedPaths): void
    {
        $privatizer = app(ProtectedFilePrivatizer::class);
        $targets = [];
        foreach (LearningResource::query()->where('course_id', $course->id)->where('is_free', false)->orderBy('id')->lockForUpdate()->get() as $resource) {
            foreach (['file_path', 'media_url'] as $field) {
                if (! empty($resource->{$field})) {
                    $targets[] = ['table' => 'resources', 'id' => $resource->id, 'field' => $field, 'path' => $resource->{$field}];
                }
            }
        }
        foreach (Lesson::query()->where('course_id', $course->id)->orderBy('id')->lockForUpdate()->get() as $lesson) {
            if (! $lesson->is_free_preview) {
                foreach (['media_url', 'attachment_path'] as $field) {
                    if (! empty($lesson->{$field})) {
                        $targets[] = ['table' => 'lessons', 'id' => $lesson->id, 'field' => $field, 'path' => $lesson->{$field}];
                    }
                }
            }
        }
        foreach (Exercise::query()->where('course_id', $course->id)->orderBy('id')->lockForUpdate()->get() as $exercise) {
            if (! empty($exercise->media_url)) {
                $targets[] = ['table' => 'exercises', 'id' => $exercise->id, 'field' => 'media_url', 'path' => $exercise->media_url];
            }
            foreach ($exercise->questions()->orderBy('id')->lockForUpdate()->get() as $question) {
                foreach (['image_path', 'audio_url'] as $field) {
                    if (! empty($question->{$field})) {
                        $targets[] = ['table' => 'questions', 'id' => $question->id, 'field' => $field, 'path' => $question->{$field}];
                    }
                }
            }
        }

        $normalized = [];
        foreach ($targets as $target) {
            $result = $privatizer->stageReference($target['path']);
            if (! $result['ok']) {
                throw ValidationException::withMessages(['price' => $result['message']]);
            }
            if ($result['path'] !== null) {
                $normalized[] = [$target['table'], $target['id'], $target['field'], $result['path']];
                $stagedPaths[] = $result['path'];
            }
        }
        foreach ($normalized as [$table, $id, $field, $path]) {
            DB::table($table)->where('id', $id)->update([$field => $path]);
        }
    }

    /** Protect one lesson reference before content becomes non-preview on a paid course. */
    private function protectLessonReferences(Course $course, array &$data, ?int $lessonId = null): void
    {
        $paid = (int) $course->finalPrice() > 0;
        $willBePreview = (bool) ($data['is_free_preview'] ?? false);
        if (! $paid || $willBePreview) {
            return;
        }
        $privatizer = app(ProtectedFilePrivatizer::class);
        foreach (['media_url', 'attachment_path'] as $field) {
            if (! empty($data[$field])) {
                $result = $privatizer->stageReference((string) $data[$field]);
                if (! $result['ok']) {
                    throw ValidationException::withMessages([$field => $result['message']]);
                }
                $data[$field] = $result['path'];
                $path = $result['path'];
                if ($path !== null) {
                    DB::afterCommit(function () use ($privatizer, $path, $lessonId, $field) {
                        $privatizer->removePublicIfUnreferenced((string) $path, [
                            'table' => 'lessons',
                            'id' => (int) ($lessonId ?? 0),
                            'field' => $field,
                        ]);
                    });
                }
            }
        }
    }

    public function destroy(Course $course)
    {
        $archived = DB::transaction(function () use ($course) {
            $locked = Course::query()->lockForUpdate()->findOrFail($course->id);
            $hasHistory = $locked->enrollments()->exists()
                || Order::query()->where('orderable_type', Course::class)->where('orderable_id', $locked->id)->exists()
                || Payment::query()->whereHas('order', fn ($q) => $q->where('orderable_type', Course::class)->where('orderable_id', $locked->id))->exists()
                || Submission::query()->where('course_id', $locked->id)->exists()
                || ExerciseAttempt::query()->whereHas('exercise', fn ($q) => $q->where('course_id', $locked->id))->exists()
                || Certificate::query()->where('course_id', $locked->id)->exists()
                || LearningResource::query()->where('course_id', $locked->id)->exists()
                || LessonProgress::query()->where('course_id', $locked->id)->exists();

            if ($hasHistory) {
                $locked->update(['status' => 'archived']);
                AuditService::log('admin.courses.archive', $locked);

                return true;
            }
            AuditService::log('admin.courses.delete', $locked);
            $locked->delete();

            return false;
        });

        $message = $archived
            ? __('This course has enrollments, orders or learning history. It was archived instead of deleted.')
            : __('Saved.');

        return redirect()->route('admin.courses.index')->with('status', $message);
    }

    public function content(Course $course)
    {
        $course->load(['chapters.lessons', 'lessons']);

        return view('admin.courses.content', ['course' => $course]);
    }

    public function storeChapter(Request $request, Course $course)
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:200']]);
        $chapter = DB::transaction(function () use ($course, $data) {
            $locked = Course::query()->lockForUpdate()->findOrFail($course->id);
            $position = (int) $locked->chapters()->max('position') + 1;
            $chapter = $locked->chapters()->create(['title' => $data['title'], 'position' => $position]);
            AuditService::log('admin.chapters.create', $chapter);

            return $chapter;
        });

        return back()->with('status', __('Saved.'));
    }

    /** @param int[] $lessonIds */
    private function lessonIdsRequiredByCycles(array $lessonIds): bool
    {
        if ($lessonIds === []) {
            return false;
        }
        $required = array_map('intval', $lessonIds);
        $found = false;
        EnrollmentCycle::query()->whereNotNull('required_lesson_ids')->orderBy('id')
            ->chunkById(200, function ($cycles) use ($required, &$found) {
                foreach ($cycles as $cycle) {
                    if (array_intersect($cycle->requiredLessonIds(), $required) !== []) {
                        $found = true;

                        return false;
                    }
                }

                return true;
            });

        return $found;
    }

    public function updateChapter(Request $request, Course $course, Chapter $chapter)
    {
        abort_unless($chapter->course_id === $course->id, 404);
        $data = $request->validate(['title' => ['required', 'string', 'max:200']]);
        $chapter->update($data);

        return back()->with('status', __('Saved.'));
    }

    public function destroyChapter(Course $course, Chapter $chapter)
    {
        abort_unless($chapter->course_id === $course->id, 404);
        $blocked = DB::transaction(function () use ($course, $chapter) {
            // Lock order: course -> chapter -> lessons, matching progress/attempt creation.
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $lockedChapter = Chapter::query()->where('course_id', $lockedCourse->id)->lockForUpdate()->findOrFail($chapter->id);
            $lessons = Lesson::query()->where('chapter_id', $lockedChapter->id)->orderBy('id')->lockForUpdate()->get();
            $lessonIds = $lessons->pluck('id');
            $exerciseIds = $lessonIds->isEmpty() ? collect() : Exercise::query()->whereIn('lesson_id', $lessonIds)->orderBy('id')->lockForUpdate()->pluck('id');
            $hasHistory = LessonProgress::query()->whereIn('lesson_id', $lessonIds)->exists()
                || ExerciseAttempt::query()->whereIn('exercise_id', $exerciseIds)->exists()
                || Submission::query()->whereIn('exercise_id', $exerciseIds)->exists()
                || $this->lessonIdsRequiredByCycles($lessonIds->all());
            if ($hasHistory) {
                return true;
            }
            AuditService::log('admin.chapters.delete', $lockedChapter);
            $lockedChapter->delete();

            return false;
        });
        if ($blocked) {
            return back()->withErrors(['record' => __('This chapter has learner progress or graded work and cannot be deleted.')]);
        }

        return back()->with('status', __('Saved.'));
    }

    private function chapterHasLearningHistory(Chapter $chapter): bool
    {
        $lessonIds = Lesson::query()->where('chapter_id', $chapter->id)->pluck('id');
        if ($lessonIds->isEmpty()) {
            return false;
        }
        $exerciseIds = Exercise::query()->whereIn('lesson_id', $lessonIds)->pluck('id');

        return LessonProgress::query()->whereIn('lesson_id', $lessonIds)->exists()
            || ExerciseAttempt::query()->whereIn('exercise_id', $exerciseIds)->exists()
            || Submission::query()->whereIn('exercise_id', $exerciseIds)->exists();
    }

    public function moveChapter(Course $course, Chapter $chapter, string $direction)
    {
        abort_unless($chapter->course_id === $course->id, 404);
        DB::transaction(function () use ($course, $chapter, $direction) {
            $locked = Course::query()->lockForUpdate()->findOrFail($course->id);
            $chapters = $locked->chapters()->lockForUpdate()->get()->values();
            $index = $chapters->search(fn ($c) => $c->id === $chapter->id);
            $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
            if ($swapWith >= 0 && $swapWith < $chapters->count()) {
                $other = $chapters[$swapWith];
                $chapter = Chapter::query()->lockForUpdate()->findOrFail($chapter->id);
                $a = $chapter->position;
                $chapter->update(['position' => $other->position]);
                Chapter::query()->whereKey($other->id)->update(['position' => $a]);
            }
        });

        return back();
    }

    public function storeLesson(Request $request, Course $course)
    {
        $data = $this->validatedLesson($request, $course);
        $chapterId = $request->input('chapter_id');
        DB::transaction(function () use ($course, $chapterId, $data) {
            $locked = Course::query()->lockForUpdate()->findOrFail($course->id);
            $this->protectLessonReferences($locked, $data);
            if ($chapterId) {
                abort_unless($locked->chapters()->where('id', $chapterId)->exists(), 422);
                $data['chapter_id'] = $chapterId;
            }
            $data['position'] = (int) $locked->lessons()->max('position') + 1;
            $lesson = $locked->lessons()->create($data + ['slug' => Lesson::uniqueSlug($locked->id, $data['title'])]);
            AuditService::log('admin.lessons.create', $lesson);
            $locked->update(['duration_minutes' => (int) $locked->lessons()->sum('duration_minutes')]);
        });

        return back()->with('status', __('Saved.'));
    }

    public function editLesson(Course $course, Lesson $lesson)
    {
        abort_unless($lesson->course_id === $course->id, 404);

        return view('admin.courses.lesson', ['course' => $course, 'lesson' => $lesson]);
    }

    public function updateLesson(Request $request, Course $course, Lesson $lesson)
    {
        abort_unless($lesson->course_id === $course->id, 404);
        $data = $this->validatedLesson($request, $course);
        $chapterId = $request->input('chapter_id');
        DB::transaction(function () use ($course, $lesson, $data, $chapterId) {
            // Same lock order as progress/attempt creation: course -> lesson.
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $lockedLesson = Lesson::query()->where('course_id', $lockedCourse->id)->lockForUpdate()->findOrFail($lesson->id);
            $this->protectLessonReferences($lockedCourse, $data, (int) $lockedLesson->id);
            if ($chapterId) {
                abort_unless($lockedCourse->chapters()->where('id', $chapterId)->exists(), 422);
                $data['chapter_id'] = $chapterId;
            } else {
                $data['chapter_id'] = null;
            }
            $lockedLesson->update($data);
            $lockedCourse->update(['duration_minutes' => (int) $lockedCourse->lessons()->sum('duration_minutes')]);
            AuditService::log('admin.lessons.update', $lockedLesson, ['course_id' => $lockedCourse->id]);
        });

        return redirect()->route('admin.courses.content', $course)->with('status', __('Saved.'));
    }

    public function destroyLesson(Course $course, Lesson $lesson)
    {
        abort_unless($lesson->course_id === $course->id, 404);
        $blocked = DB::transaction(function () use ($course, $lesson) {
            // Lock order: course -> lesson, matching progress/attempt creation.
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $lockedLesson = Lesson::query()->where('course_id', $lockedCourse->id)->lockForUpdate()->findOrFail($lesson->id);
            $exerciseIds = Exercise::query()->where('lesson_id', $lockedLesson->id)->orderBy('id')->lockForUpdate()->pluck('id');
            $hasHistory = LessonProgress::query()->where('lesson_id', $lockedLesson->id)->exists()
                || ExerciseAttempt::query()->whereIn('exercise_id', $exerciseIds)->exists()
                || Submission::query()->whereIn('exercise_id', $exerciseIds)->exists()
                || $this->lessonIdsRequiredByCycles([(int) $lockedLesson->id]);
            if ($hasHistory) {
                return true;
            }
            AuditService::log('admin.lessons.delete', $lockedLesson);
            $lockedLesson->delete();
            $lockedCourse->update(['duration_minutes' => (int) $lockedCourse->lessons()->sum('duration_minutes')]);

            return false;
        });
        if ($blocked) {
            return back()->withErrors(['record' => __('This lesson has learner progress or graded work and cannot be deleted.')]);
        }

        return back()->with('status', __('Saved.'));
    }

    public function moveLesson(Course $course, Lesson $lesson, string $direction)
    {
        abort_unless($lesson->course_id === $course->id, 404);
        DB::transaction(function () use ($course, $lesson, $direction) {
            $locked = Course::query()->lockForUpdate()->findOrFail($course->id);
            $lessons = $locked->lessons()->lockForUpdate()->get()->values();
            $index = $lessons->search(fn ($l) => $l->id === $lesson->id);
            $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
            if ($swapWith >= 0 && $swapWith < $lessons->count()) {
                $other = $lessons[$swapWith];
                $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);
                $a = $lesson->position;
                $lesson->update(['position' => $other->position]);
                Lesson::query()->whereKey($other->id)->update(['position' => $a]);
            }
        });

        return back();
    }

    private function validated(Request $request, ?Course $course): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'slug' => ['nullable', 'string', 'max:200', 'regex:/^[a-z0-9-]+$/', Rule::unique('courses', 'slug')->ignore($course?->id)],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:50000'],
            'level' => ['required', 'in:'.implode(',', Course::LEVELS)],
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where(fn ($q) => $q->where('type', 'course'))],
            'teacher_id' => ['nullable', Rule::exists('users', 'id')->where(fn ($q) => $q->where('role', 'teacher')->where(fn ($x) => $x->where('is_active', true)->orWhere('id', $course?->teacher_id)))],
            'price' => ['required', 'integer', 'min:0'],
            'sale_price' => ['nullable', 'integer', 'min:0'],
            'thumbnail' => ['nullable', 'string', 'max:500'],
            'objectives' => ['nullable', 'string', 'max:3000'],
            'prerequisites' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:draft,published,archived'],
            'is_featured' => ['nullable', 'boolean'],
            'completion_min_watch_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'completion_require_exercises' => ['nullable', 'boolean'],
            'certificate_enabled' => ['nullable', 'boolean'],
        ]);
        $data['slug'] = $data['slug'] ?: $this->uniqueCourseSlug($data['title'], $course?->id);
        $data['objectives'] = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($data['objectives'] ?? '')))));
        $data['is_featured'] = $request->boolean('is_featured');
        $data['completion_require_exercises'] = $request->boolean('completion_require_exercises');
        $data['certificate_enabled'] = $request->boolean('certificate_enabled');
        if ($data['sale_price'] !== null && $data['sale_price'] >= $data['price']) {
            $data['sale_price'] = null;
        }

        return $data;
    }

    private function uniqueCourseSlug(string $title, ?int $ignoreId): string
    {
        $base = Str::slug($title) ?: 'course';
        $slug = $base;
        $i = 2;
        while (Course::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    private function validatedLesson(Request $request, Course $course): array
    {
        $request->merge([
            'is_free_preview' => $request->boolean('is_free_preview'),
            'downloadable' => $request->boolean('downloadable'),
        ]);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'type' => ['required', Rule::in(Lesson::TYPES)],
            'content' => ['nullable', 'string', 'max:100000'],
            'media_url' => ['nullable', 'string', 'max:500', function ($attribute, $value, $fail) {
                if (! is_string($value) || str_contains($value, '..') || ! preg_match('#^(https?://|/|[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$)#', $value)) {
                    $fail('Invalid media reference.');
                }
            }],
            'attachment_path' => ['nullable', 'string', 'max:500', 'regex:/^(?!\/)(?!.*\.\.)[A-Za-z0-9_.\/-]+$/'],
            'duration_minutes' => ['required', 'integer', 'min:0', 'max:600'],
            'objectives' => ['nullable', 'string', 'max:2000'],
            'is_free_preview' => ['boolean'],
            'downloadable' => ['boolean'],
        ]);
        if (in_array($data['type'], ['video', 'audio'], true) && (int) $data['duration_minutes'] <= 0) {
            throw ValidationException::withMessages([
                'duration_minutes' => __('Video and audio lessons need a duration greater than zero so progress has a real threshold.'),
            ]);
        }
        if (! empty($data['media_url']) && preg_match('#^(https?:)?//#i', trim((string) $data['media_url']))
            && ! $data['is_free_preview'] && (int) $course->finalPrice() > 0) {
            throw ValidationException::withMessages([
                'media_url' => __('External URLs are public and cannot protect paid lesson media. Upload it to private storage.'),
            ]);
        }

        return $data;
    }
}
