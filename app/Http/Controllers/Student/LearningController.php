<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Services\EnrollmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class LearningController extends Controller
{
    public function __construct(private EnrollmentService $enrollments) {}

    private function ensureCourseVisible(Request $request, Course $course): void
    {
        $user = $request->user();
        $hasAccess = $user && $this->enrollments->hasAccess($user, $course);
        $canPreview = $user && ($user->isAdmin() || ($user->isTeacher() && (int) $course->teacher_id === (int) $user->id));
        // Archived courses keep existing students. Draft/unpublished courses stay hidden from others.
        abort_unless($course->isPublished() || $canPreview || ($course->status === 'archived' && $hasAccess), 404);
    }

    public function course(Request $request, Course $course)
    {
        abort_unless(feature_enabled('courses'), 404);
        $this->ensureCourseVisible($request, $course);
        abort_unless($this->enrollments->hasAccess($request->user(), $course), 403);
        $course->load(['chapters.lessons', 'lessons', 'teacher']);
        $cycleId = $this->enrollments->activeCycle($request->user(), $course)?->id;
        $progressQuery = LessonProgress::query()->where('user_id', $request->user()->id)->where('course_id', $course->id);
        $cycleId ? $progressQuery->where('cycle_id', $cycleId) : $progressQuery->whereNull('cycle_id');
        $progressMap = $progressQuery->get()->keyBy('lesson_id');

        return view('student.course', [
            'course' => $course,
            'progressMap' => $progressMap,
            'summary' => $this->enrollments->progressSummary($request->user(), $course),
            'enrollment' => $this->enrollments->enrollmentFor($request->user(), $course),
            'firstLesson' => $course->lessons->first(),
            'exercises' => $course->exercises()->where('is_published', true)->get(),
        ]);
    }

    public function lesson(Request $request, Course $course, Lesson $lesson)
    {
        abort_unless(feature_enabled('courses'), 404);
        abort_unless($lesson->course_id === $course->id, 404);
        $this->ensureCourseVisible($request, $course);
        $hasAccess = $this->enrollments->hasAccess($request->user(), $course);
        abort_unless($hasAccess || ($course->isPublished() && $lesson->is_free_preview), 403);

        $ordered = $course->lessons()->get();
        $index = $ordered->search(fn ($l) => $l->id === $lesson->id);
        $cycleId = $this->enrollments->activeCycle($request->user(), $course)?->id;
        $progressQuery = LessonProgress::query()->where('user_id', $request->user()->id)->where('lesson_id', $lesson->id);
        $cycleId ? $progressQuery->where('cycle_id', $cycleId) : $progressQuery->whereNull('cycle_id');
        $progress = $progressQuery->first();
        $completedQuery = LessonProgress::query()->where('user_id', $request->user()->id)->where('course_id', $course->id)->whereNotNull('completed_at');
        $cycleId ? $completedQuery->where('cycle_id', $cycleId) : $completedQuery->whereNull('cycle_id');
        $completedIds = $completedQuery->pluck('lesson_id')->all();

        return view('student.lesson', [
            'course' => $course,
            'lesson' => $lesson,
            'chapters' => $course->chapters()->with('lessons')->get(),
            'progress' => $progress,
            'hasAccess' => $hasAccess,
            'completedIds' => $completedIds,
            'prevLesson' => $index > 0 ? $ordered[$index - 1] : null,
            'nextLesson' => $index < $ordered->count() - 1 ? $ordered[$index + 1] : null,
            'exercises' => $lesson->exercises()->where('is_published', true)->get(),
            'summary' => $this->enrollments->progressSummary($request->user(), $course),
        ]);
    }

    public function progress(Request $request, Course $course, Lesson $lesson)
    {
        abort_unless(feature_enabled('courses'), 404);
        abort_unless($lesson->course_id === $course->id, 404);
        $this->ensureCourseVisible($request, $course);
        $hasAccess = $this->enrollments->hasAccess($request->user(), $course);
        abort_unless($hasAccess || ($course->isPublished() && $lesson->is_free_preview), 403);

        $data = $request->validate([
            'watched_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'last_position' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'complete' => ['nullable', 'boolean'],
        ]);
        $progress = $this->enrollments->recordProgress(
            $request->user(),
            $course,
            $lesson,
            (int) ($data['watched_seconds'] ?? 0),
            (int) ($data['last_position'] ?? 0),
            (bool) ($data['complete'] ?? false),
        );
        $summary = $this->enrollments->progressSummary($request->user(), $course);
        $enrollment = $this->enrollments->activeEnrollment($request->user(), $course);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'completed' => (bool) $progress->completed_at,
                'watched_seconds' => $progress->watched_seconds,
                'course_percent' => $summary['percent'],
                'course_completed' => (bool) $enrollment?->completed_at,
            ]);
        }

        return back()->with('status', $progress->completed_at ? __('Saved.') : __('Progress saved.'));
    }

    public function attachment(Request $request, Course $course, Lesson $lesson)
    {
        abort_unless(feature_enabled('courses'), 404);
        abort_unless($lesson->course_id === $course->id, 404);
        $this->ensureCourseVisible($request, $course);
        $hasAccess = $this->enrollments->hasAccess($request->user(), $course);
        abort_unless($hasAccess || ($course->isPublished() && $lesson->is_free_preview), 403);
        abort_unless($lesson->downloadable && $lesson->attachment_path, 404);
        abort_if(str_contains($lesson->attachment_path, '..') || str_starts_with($lesson->attachment_path, '/'), 404);
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        if (Storage::disk('local')->exists($lesson->attachment_path)) {
            return Storage::disk('local')->download($lesson->attachment_path, basename($lesson->attachment_path), $headers);
        }
        // Legacy public fallback is allowed only for free preview lessons.
        if ($lesson->is_free_preview && Storage::disk('public')->exists($lesson->attachment_path)) {
            return Storage::disk('public')->download($lesson->attachment_path, basename($lesson->attachment_path), $headers);
        }
        abort(404);
    }
}
