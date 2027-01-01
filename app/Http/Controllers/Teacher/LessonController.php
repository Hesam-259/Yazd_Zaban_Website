<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Lesson;
use App\Services\AuditService;
use App\Services\ProtectedFilePrivatizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LessonController extends Controller
{
    private function authorizeCourse(Request $request, Course $course): void
    {
        abort_unless($course->teacher_id === $request->user()->id || $request->user()->isAdmin(), 403);
    }

    public function edit(Request $request, Course $course, Lesson $lesson)
    {
        $this->authorizeCourse($request, $course);
        abort_unless($lesson->course_id === $course->id, 404);

        return view('teacher.lesson', ['course' => $course, 'lesson' => $lesson]);
    }

    public function update(Request $request, Course $course, Lesson $lesson)
    {
        $this->authorizeCourse($request, $course);
        abort_unless($lesson->course_id === $course->id, 404);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:190'],
            'type' => ['required', Rule::in(Lesson::TYPES)],
            'content' => ['nullable', 'string', 'max:50000'],
            'media_url' => ['nullable', 'string', 'max:500', function ($attribute, $value, $fail) {
                if (! is_string($value) || str_contains($value, '..') || ! preg_match('#^(https?://|/|[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$)#', $value)) {
                    $fail('Invalid media reference.');
                }
            }],
            'duration_minutes' => ['required', 'integer', 'min:0', 'max:600'],
            'objectives' => ['nullable', 'string', 'max:1000'],
            'is_free_preview' => ['nullable', 'boolean'],
            'downloadable' => ['nullable', 'boolean'],
        ]);
        $data['is_free_preview'] = (bool) ($data['is_free_preview'] ?? false);
        $data['downloadable'] = (bool) ($data['downloadable'] ?? false);
        DB::transaction(function () use ($course, $lesson, $data) {
            // Same lock order as progress/attempt creation: course -> lesson.
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $lockedLesson = Lesson::query()->where('course_id', $lockedCourse->id)->lockForUpdate()->findOrFail($lesson->id);
            if ((int) $lockedCourse->finalPrice() > 0 && ! $data['is_free_preview']) {
                if (! empty($data['media_url']) && preg_match('#^(https?:)?//#i', trim((string) $data['media_url']))) {
                    throw ValidationException::withMessages([
                        'media_url' => __('External URLs are public and cannot protect paid lesson media. Upload it to private storage.'),
                    ]);
                }
                if (! empty($data['media_url'])) {
                    $result = app(ProtectedFilePrivatizer::class)->stageReference((string) $data['media_url']);
                    if (! $result['ok']) {
                        throw ValidationException::withMessages(['media_url' => $result['message']]);
                    }
                    $data['media_url'] = $result['path'];
                    $path = $result['path'];
                    if ($path !== null) {
                        DB::afterCommit(function () use ($path, $lockedLesson) {
                            app(ProtectedFilePrivatizer::class)->removePublicIfUnreferenced((string) $path, [
                                'table' => 'lessons',
                                'id' => (int) $lockedLesson->id,
                                'field' => 'media_url',
                            ]);
                        });
                    }
                }
            }
            $lockedLesson->update($data);
            $lockedCourse->update(['duration_minutes' => (int) $lockedCourse->lessons()->sum('duration_minutes')]);
            AuditService::log('teacher.lesson.update', $lockedLesson, ['course_id' => $lockedCourse->id]);
        });

        return back()->with('status', __('Saved.'));
    }
}
