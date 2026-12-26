<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Services\EnrollmentService;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    public function index(Request $request)
    {
        return view('teacher.courses', [
            'courses' => $request->user()->coursesTaught()->withCount(['enrollments as students_count' => fn ($q) => $q->where('status', 'active')])->latest()->get(),
        ]);
    }

    public function show(Request $request, Course $course)
    {
        abort_unless($course->teacher_id === $request->user()->id || $request->user()->isAdmin(), 403);
        $enrollments = Enrollment::query()->where('course_id', $course->id)->with('user')->latest()->get();
        $service = app(EnrollmentService::class);
        foreach ($enrollments as $enrollment) {
            $enrollment->setAttribute('summary', $service->progressSummary($enrollment->user, $course));
        }

        return view('teacher.course', [
            'course' => $course->load(['chapters.lessons', 'lessons']),
            'enrollments' => $enrollments,
            'exercises' => Exercise::query()->where('course_id', $course->id)->withCount('questions')->get(),
        ]);
    }
}
