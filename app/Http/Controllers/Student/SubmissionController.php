<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Exercise;
use App\Models\Submission;
use App\Services\EnrollmentService;
use App\Services\ProtectedMediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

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

        $prompt = $exercise ? $this->promptFor($exercise) : null;
        $exerciseExternal = $exercise?->media_url && preg_match('#^(https?:)?//#i', trim((string) $exercise->media_url));
        $exercisePaid = $exercise?->course && (int) $exercise->course->finalPrice() > 0;
        $promptMedia = $exercise && $exercise->media_url && (! $exerciseExternal || ! $exercisePaid)
            ? protected_media_url('exercise', $exercise->id, 'media_url', $exercise->media_url)
            : null;

        return view('student.submissions.create', [
            'exercise' => $exercise,
            'type' => $type,
            'prompt' => $prompt,
            'promptMedia' => $promptMedia,
        ]);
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
            // Validate detected MIME type and store with the canonical extension so the
            // filename, MIME type, response header and file bytes stay consistent.
            $allowed = [
                'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3',
                'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
                'audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a',
                'audio/webm' => 'webm',
            ];
            $mime = strtolower((string) $file->getMimeType());
            if (! isset($allowed[$mime]) || ! $file->isValid() || (int) $file->getSize() <= 0) {
                return back()->withInput()->withErrors(['audio' => __('media.invalid_type')]);
            }
            $name = Str::uuid()->toString().'.'.$allowed[$mime];
            $audioPath = $file->storeAs('submissions/audio', $name, 'local');
            if (! $audioPath || ! Storage::disk('local')->exists($audioPath) || (int) Storage::disk('local')->size($audioPath) <= 0) {
                if ($audioPath) {
                    Storage::disk('local')->delete($audioPath);
                }

                return back()->withInput()->withErrors(['audio' => __('media.upload_failed')]);
            }
        }
        $submission = null;
        try {
            $cycleId = null;
            if ($exercise && $exercise->course_id) {
                $enrollment = $enrollments->activeEnrollment($request->user(), $exercise->course);
                if ($enrollment) {
                    $cycleId = $enrollments->activeCycle($request->user(), $exercise->course)?->id;
                }
            }
            $prompt = $exercise ? $this->promptFor($exercise) : ($data['prompt'] ?? null);
            $submission = Submission::create([
                'user_id' => $request->user()->id,
                'exercise_id' => $exercise?->id,
                'course_id' => $exercise?->course_id,
                'cycle_id' => $cycleId,
                'type' => $data['type'],
                'prompt' => $prompt,
                'prompt_media_url' => $exercise?->media_url,
                'exercise_version' => $exercise ? (int) ($exercise->content_version ?: 1) : null,
                'audio_path' => $audioPath,
                'text_content' => $data['text_content'] ?? null,
                'status' => 'pending',
            ]);
        } catch (Throwable $e) {
            if ($audioPath) {
                Storage::disk('local')->delete($audioPath);
            }

            return back()->withInput()->withErrors(['submission' => __('Could not save the submission.')]);
        }

        return redirect()->route('submissions.show', $submission)->with('status', __('Saved.'));
    }

    private function promptFor(Exercise $exercise): string
    {
        $passage = trim((string) ($exercise->passage ?? ''));
        if ($passage !== '') {
            return $passage;
        }
        $question = $exercise->questions()
            ->whereIn('type', ['essay', 'audio'])
            ->orderBy('position')->orderBy('id')->value('question');
        if ($question) {
            return (string) $question;
        }
        $first = $exercise->questions()->orderBy('position')->orderBy('id')->value('question');

        return (string) ($first ?: ($exercise->instructions ?? $exercise->title));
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

    public function audio(Request $request, Submission $submission, ProtectedMediaService $media)
    {
        $user = $request->user();
        $allowed = $submission->user_id === $user->id || $this->canReview($user, $submission);
        abort_unless($allowed, 403);
        $path = $media->normalizePath($submission->audio_path);
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return $media->stream($path, $media->mimeForPath($path), basename($path), false, $request);
    }
}
