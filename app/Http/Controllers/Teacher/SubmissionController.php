<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Submission;
use App\Services\AuditService;
use App\Services\EnrollmentService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubmissionController extends Controller
{
    public function index(Request $request)
    {
        $teacher = $request->user();
        $courseIds = $teacher->coursesTaught()->pluck('id');
        $query = Submission::query()->with(['user', 'course', 'exercise'])
            ->where(function ($q) use ($courseIds, $teacher) {
                $q->whereIn('course_id', $courseIds)
                    ->orWhereHas('exercise.course', fn ($c) => $c->where('teacher_id', $teacher->id))
                    ->orWhereHas('exercise', fn ($e) => $e->whereNull('course_id')->where('created_by', $teacher->id));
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
        $rules = [
            'feedback' => ['required', 'string', 'max:5000'],
            'score' => ['required', 'numeric', 'min:0', 'max:100'],
        ];
        foreach (array_keys(Submission::RUBRIC) as $key) {
            $rules['rubric.'.$key] = ['nullable', 'numeric', 'min:0', 'max:9'];
        }
        $data = $request->validate($rules);

        $submission = DB::transaction(function () use ($submission, $data, $request) {
            $locked = Submission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($locked->graded_at || $locked->status === 'graded') {
                DB::table('submission_grade_history')->insert([
                    'submission_id' => $locked->id,
                    'graded_by' => $locked->graded_by,
                    'score' => $locked->score,
                    'rubric' => $locked->rubric ? json_encode($locked->rubric, JSON_UNESCAPED_UNICODE) : null,
                    'feedback' => $locked->feedback,
                    'graded_at' => $locked->graded_at,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $locked->update([
                'score' => $data['score'],
                'feedback' => $data['feedback'],
                'rubric' => $data['rubric'] ?? null,
                'status' => 'graded',
                'graded_by' => $request->user()->id,
                'graded_at' => now(),
            ]);
            AuditService::log('submission.grade', $locked, ['score' => $data['score'], 'grader_id' => $request->user()->id]);

            return $locked->refresh();
        });

        $submission->load('exercise.course');
        $course = $submission->course ?? $submission->exercise?->course;
        if ($course && $submission->cycle_id && $submission->user) {
            app(EnrollmentService::class)->refreshCompletion($submission->user, $course);
        }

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
        $ownsCourse = $course && (int) $course->teacher_id === (int) $user->id;
        $ownsStandalone = ! $course && $submission->exercise && (int) $submission->exercise->created_by === (int) $user->id;
        abort_unless($user->isTeacher() && ($ownsCourse || $ownsStandalone), 403);
    }
}
