<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Exercise;
use App\Models\Submission;
use App\Services\EnrollmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SubmissionController extends Controller
{
    public function index(Request $request)
    {
        return view('student.submissions.index', [
            'submissions' => Submission::query()->where('user_id', $request->user()->id)->with('exercise')->latest()->paginate(10),
        ]);
    }

    public function create(Request $request, EnrollmentService $enrollments)
    {
        $exercise = null;
        if ($request->filled('exercise_id')) {
            $exercise = Exercise::query()->where('is_published', true)->find($request->integer('exercise_id'));
            abort_unless($exercise && $enrollments->canAccessExercise($request->user(), $exercise), 404);
        }
        $type = $request->input('type', $exercise && in_array($exercise->type, ['speaking', 'pronunciation'], true) ? 'speaking' : 'writing');
        abort_unless(in_array($type, ['writing', 'speaking'], true), 404);
        if ($exercise) {
            $expected = $this->expectedSubmissionType($exercise);
            abort_unless($expected && $expected === $type, 404);
        }

        return view('student.submissions.create', ['exercise' => $exercise, 'type' => $type]);
    }

    public function store(Request $request, EnrollmentService $enrollments)
    {
        $data = $request->validate([
            'type' => ['required', 'in:writing,speaking'],
            'exercise_id' => ['nullable', 'integer'],
            'prompt' => ['nullable', 'string', 'max:1000'],
            'text_content' => ['required_if:type,writing', 'nullable', 'string', 'max:20000'],
            'audio' => ['required_if:type,speaking', 'nullable', 'file', 'mimes:mp3,wav,ogg,m4a,webm', 'max:'.(int) config('yazd.uploads.submission_audio_kb', 20480)],
        ]);
        $exercise = null;
        if (! empty($data['exercise_id'])) {
            $exercise = Exercise::query()->where('is_published', true)->find($data['exercise_id']);
            if (! $exercise || ! $enrollments->canAccessExercise($request->user(), $exercise)) {
                return back()->withInput()->withErrors(['exercise_id' => __('You do not have access to this exercise.')]);
            }
            if ($this->expectedSubmissionType($exercise) !== $data['type']) {
                return back()->withInput()->withErrors(['type' => __('The submission type does not match this exercise.')]);
            }
        }
        $audioPath = null;
        if ($request->hasFile('audio')) {
            $file = $request->file('audio');
            // Validate detected MIME type, not only the extension.
            $allowed = ['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/ogg', 'audio/mp4', 'audio/webm', 'audio/x-m4a'];
            if (! in_array($file->getMimeType(), $allowed, true)) {
                return back()->withInput()->withErrors(['audio' => __('media.invalid_type')]);
            }
            $audioPath = $file->store('submissions/audio', 'local');
        }
        $submission = Submission::create([
            'user_id' => $request->user()->id,
            'exercise_id' => $exercise?->id,
            'course_id' => $exercise?->course_id,
            'type' => $data['type'],
            'prompt' => $data['prompt'] ?? $exercise?->instructions,
            'audio_path' => $audioPath,
            'text_content' => $data['text_content'] ?? null,
            'status' => 'pending',
        ]);

        return redirect()->route('submissions.show', $submission)->with('status', __('Saved.'));
    }

    private function expectedSubmissionType(Exercise $exercise): ?string
    {
        if (in_array($exercise->type, ['speaking', 'pronunciation'], true)) {
            return 'speaking';
        }
        if ($exercise->type === 'writing') {
            return 'writing';
        }

        return null;
    }

    private function canReview($user, Submission $submission): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if (! $user->isTeacher()) {
            return false;
        }
        $course = $submission->course ?? $submission->exercise?->course;
        if ($course && (int) $course->teacher_id === (int) $user->id) {
            return true;
        }

        return ! $course && $submission->exercise && (int) $submission->exercise->created_by === (int) $user->id;
    }

    public function show(Request $request, Submission $submission)
    {
        $user = $request->user();
        abort_unless($submission->user_id === $user->id || $this->canReview($user, $submission), 403);

        return view('student.submissions.show', ['submission' => $submission->load(['exercise', 'grader', 'user', 'course'])]);
    }

    public function audio(Request $request, Submission $submission)
    {
        $user = $request->user();
        $allowed = $submission->user_id === $user->id || $this->canReview($user, $submission);
        abort_unless($allowed, 403);
        abort_unless($submission->audio_path && ! str_contains($submission->audio_path, '..'), 404);
        abort_unless(Storage::disk('local')->exists($submission->audio_path), 404);

        return Storage::disk('local')->response($submission->audio_path, null, [
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
