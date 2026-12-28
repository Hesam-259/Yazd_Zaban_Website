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

    public function course(Request $request, Course $course)
    {
        abort_unless($course->isPublished() || $request->user()->isAdmin(), 404);
        abort_unless($this->enrollments->hasAccess($request->user(), $course), 403);
        $course->load(['chapters.lessons', 'lessons', 'teacher']);
        $progressMap = LessonProgress::query()->where('user_id', $request->user()->id)->where('course_id', $course->id)->get()->keyBy('lesson_id');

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
        abort_unless($lesson->course_id === $course->id, 404);
        $hasAccess = $this->enrollments->hasAccess($request->user(), $course);
        abort_unless($hasAccess || $lesson->is_free_preview, 403);

        $ordered = $course->lessons()->get();
        $index = $ordered->search(fn ($l) => $l->id === $lesson->id);
        $progress = LessonProgress::query()->where('user_id', $request->user()->id)->where('lesson_id', $lesson->id)->first();
        $completedIds = LessonProgress::query()->where('user_id', $request->user()->id)->where('course_id', $course->id)->whereNotNull('completed_at')->pluck('lesson_id')->all();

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
        ]);
    }

    public function progress(Request $request, Course $course, Lesson $lesson)
    {
        abort_unless($lesson->course_id === $course->id, 404);
        $hasAccess = $this->enrollments->hasAccess($request->user(), $course);
        abort_unless($hasAccess || $lesson->is_free_preview, 403);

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
        $enrollment = $this->enrollments->enrollmentFor($request->user(), $course);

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
        abort_unless($lesson->course_id === $course->id, 404);
        abort_unless($this->enrollments->hasAccess($request->user(), $course) || $lesson->is_free_preview, 403);
        abort_unless($lesson->downloadable && $lesson->attachment_path, 404);
        abort_if(str_contains($lesson->attachment_path, '..') || str_starts_with($lesson->attachment_path, '/'), 404);
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        if (Storage::disk('local')->exists($lesson->attachment_path)) {
            return Storage::disk('local')->download($lesson->attachment_path, basename($lesson->attachment_path), $headers);
        }
        if (Storage::disk('public')->exists($lesson->attachment_path)) {
            return Storage::disk('public')->download($lesson->attachment_path, basename($lesson->attachment_path), $headers);
        }
        if (is_file(public_path($lesson->attachment_path))) {
            return response()->download(public_path($lesson->attachment_path), basename($lesson->attachment_path), $headers);
        }
        abort(404);
    }
}
