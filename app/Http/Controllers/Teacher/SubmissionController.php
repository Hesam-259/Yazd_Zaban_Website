<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Submission;
use App\Services\NotificationService;
use Illuminate\Http\Request;

class SubmissionController extends Controller
{
    public function index(Request $request)
    {
        $teacher = $request->user();
        $courseIds = $teacher->coursesTaught()->pluck('id');
        $query = Submission::query()->with(['user', 'course', 'exercise'])
            ->where(function ($q) use ($courseIds, $teacher) {
                $q->whereIn('course_id', $courseIds)->orWhereHas('exercise.course', fn ($c) => $c->where('teacher_id', $teacher->id));
            });
        if (in_array($request->input('status'), ['pending', 'graded'], true)) {
            $query->where('status', $request->input('status'));
        }
        if (in_array($request->input('type'), ['writing', 'speaking'], true)) {
            $query->where('type', $request->input('type'));
        }

        return view('teacher.submissions', ['submissions' => $query->latest()->paginate(15)->withQueryString()]);
    }

    public function show(Request $request, Submission $submission)
    {
        $this->authorizeSubmission($request, $submission);

        return view('teacher.submission', ['submission' => $submission->load(['user', 'course', 'exercise', 'grader'])]);
    }

    public function grade(Request $request, Submission $submission)
    {
        $this->authorizeSubmission($request, $submission);
        $rubricKeys = implode(',', array_keys(Submission::RUBRIC));
        $rules = [
            'feedback' => ['required', 'string', 'max:5000'],
            'score' => ['required', 'numeric', 'min:0', 'max:100'],
        ];
        foreach (array_keys(Submission::RUBRIC) as $key) {
            $rules['rubric.'.$key] = ['nullable', 'numeric', 'min:0', 'max:9'];
        }
        $data = $request->validate($rules);
        $submission->update([
            'score' => $data['score'],
            'feedback' => $data['feedback'],
            'rubric' => $data['rubric'] ?? null,
            'status' => 'graded',
            'graded_by' => $request->user()->id,
            'graded_at' => now(),
        ]);
        app(NotificationService::class)->send(
            $submission->user,
            __('notifications.feedback_title'),
            __('notifications.feedback_body', ['item' => $submission->exercise?->title ?? $submission->type]),
            route('submissions.show', $submission)
        );

        return back()->with('status', __('Saved.'));
    }

    private function authorizeSubmission(Request $request, Submission $submission): void
    {
        $user = $request->user();
        if ($user->isAdmin()) {
            return;
        }
        $course = $submission->course ?? $submission->exercise?->course;
        abort_unless($course && $course->teacher_id === $user->id, 403);
    }
}
