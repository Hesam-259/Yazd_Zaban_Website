<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Certificate;
use App\Models\Chapter;
use App\Models\Course;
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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
        $course->update($this->validated($request, $course));
        AuditService::log('admin.courses.update', $course);

        return redirect()->route('admin.courses.index')->with('status', __('Saved.'));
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
        $position = (int) $course->chapters()->max('position') + 1;
        $chapter = $course->chapters()->create(['title' => $data['title'], 'position' => $position]);
        AuditService::log('admin.chapters.create', $chapter);

        return back()->with('status', __('Saved.'));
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
        if ($this->chapterHasLearningHistory($chapter)) {
            return back()->withErrors(['record' => __('This chapter has learner progress or graded work and cannot be deleted.')]);
        }
        AuditService::log('admin.chapters.delete', $chapter);
        $chapter->delete();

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
        $chapters = $course->chapters()->get()->values();
        $index = $chapters->search(fn ($c) => $c->id === $chapter->id);
        $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
        if ($swapWith >= 0 && $swapWith < $chapters->count()) {
            $other = $chapters[$swapWith];
            $a = $chapter->position;
            $chapter->update(['position' => $other->position]);
            $other->update(['position' => $a]);
        }

        return back();
    }

    public function storeLesson(Request $request, Course $course)
    {
        $data = $this->validatedLesson($request, $course);
        $chapterId = $request->input('chapter_id');
        if ($chapterId) {
            abort_unless($course->chapters()->where('id', $chapterId)->exists(), 422);
            $data['chapter_id'] = $chapterId;
        }
        $data['position'] = (int) $course->lessons()->max('position') + 1;
        $lesson = $course->lessons()->create($data + ['slug' => Lesson::uniqueSlug($course->id, $data['title'])]);
        AuditService::log('admin.lessons.create', $lesson);
        $course->update(['duration_minutes' => (int) $course->lessons()->sum('duration_minutes')]);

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
        if ($chapterId) {
            abort_unless($course->chapters()->where('id', $chapterId)->exists(), 422);
            $data['chapter_id'] = $chapterId;
        } else {
            $data['chapter_id'] = null;
        }
        $lesson->update($data);
        $course->update(['duration_minutes' => (int) $course->lessons()->sum('duration_minutes')]);
        AuditService::log('admin.lessons.update', $lesson);

        return redirect()->route('admin.courses.content', $course)->with('status', __('Saved.'));
    }

    public function destroyLesson(Course $course, Lesson $lesson)
    {
        abort_unless($lesson->course_id === $course->id, 404);
        $exerciseIds = Exercise::query()->where('lesson_id', $lesson->id)->pluck('id');
        $hasHistory = LessonProgress::query()->where('lesson_id', $lesson->id)->exists()
            || ExerciseAttempt::query()->whereIn('exercise_id', $exerciseIds)->exists()
            || Submission::query()->whereIn('exercise_id', $exerciseIds)->exists();
        if ($hasHistory) {
            return back()->withErrors(['record' => __('This lesson has learner progress or graded work and cannot be deleted.')]);
        }
        AuditService::log('admin.lessons.delete', $lesson);
        $lesson->delete();
        $course->update(['duration_minutes' => (int) $course->lessons()->sum('duration_minutes')]);

        return back()->with('status', __('Saved.'));
    }

    public function moveLesson(Course $course, Lesson $lesson, string $direction)
    {
        abort_unless($lesson->course_id === $course->id, 404);
        $lessons = $course->lessons()->get()->values();
        $index = $lessons->search(fn ($l) => $l->id === $lesson->id);
        $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
        if ($swapWith >= 0 && $swapWith < $lessons->count()) {
            $other = $lessons[$swapWith];
            $a = $lesson->position;
            $lesson->update(['position' => $other->position]);
            $other->update(['position' => $a]);
        }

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
            'media_url' => ['nullable', 'url:http,https', 'max:500'],
            'attachment_path' => ['nullable', 'string', 'max:500', 'regex:/^(?!\/)(?!.*\.\.)[A-Za-z0-9_.\/-]+$/'],
            'duration_minutes' => ['required', 'integer', 'min:0', 'max:600'],
            'objectives' => ['nullable', 'string', 'max:2000'],
            'is_free_preview' => ['boolean'],
            'downloadable' => ['boolean'],
        ]);

        return $data;
    }
}
