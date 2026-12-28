<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
            'media_url' => ['nullable', 'url:http,https', 'max:500'],
            'duration_minutes' => ['required', 'integer', 'min:0', 'max:600'],
            'objectives' => ['nullable', 'string', 'max:1000'],
            'is_free_preview' => ['nullable', 'boolean'],
            'downloadable' => ['nullable', 'boolean'],
        ]);
        $data['is_free_preview'] = (bool) ($data['is_free_preview'] ?? false);
        $data['downloadable'] = (bool) ($data['downloadable'] ?? false);
        $lesson->update($data);

        return back()->with('status', __('Saved.'));
    }
}
