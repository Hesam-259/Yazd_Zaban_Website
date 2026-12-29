<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Services\EnrollmentService;
use App\Services\ExerciseService;
use Illuminate\Http\Request;

class ExerciseController extends Controller
{
    public function __construct(private ExerciseService $exercises, private EnrollmentService $enrollments) {}

    public function index(Request $request)
    {
        if (! feature_enabled('courses')) {
            abort(404);
        }
        $user = $request->user();
        $query = Exercise::query()->where('is_published', true)->with('course');

        if (! $user->isAdmin()) {
            $query->where(function ($q) use ($user) {
                // Standalone exercises are open to all active users.
                $q->whereNull('course_id')
                    // Exercises in a published course require access, unless the user teaches that course.
                    ->orWhere(function ($sub) use ($user) {
                        $sub->whereHas('course', function ($c) use ($user) {
                            $c->where('status', 'published');
                            if ($user->isTeacher()) {
                                $c->where('teacher_id', $user->id);
                            } else {
                                $c->whereIn('id', $user->enrollments()->where('status', 'active')->select('course_id'));
                            }
                        });
                    });
            });
        }

        if (in_array($request->input('type'), array_keys(Exercise::TYPES), true)) {
            $query->where('type', $request->input('type'));
        }
        if (in_array($request->input('level'), config('yazd.levels'), true)) {
            $query->where('level', $request->input('level'));
        }

        return view('student.exercises.index', [
            'exercises' => $query->latest()->paginate(12)->withQueryString(),
            'types' => Exercise::TYPES,
        ]);
    }

    public function show(Request $request, Exercise $exercise)
    {
        if (! feature_enabled('courses')) {
            abort(404);
        }
        $user = $request->user();
        $cycleId = $this->exercises->cycleIdForUser($user, $exercise);
        $inProgressQuery = ExerciseAttempt::query()->where('exercise_id', $exercise->id)->where('user_id', $user->id)
            ->where('status', 'in_progress');
        $cycleId ? $inProgressQuery->where('cycle_id', $cycleId) : $inProgressQuery->whereNull('cycle_id');
        $inProgress = $inProgressQuery->latest('id')->first();

        // An already-authorized attempt uses its snapshot even if content is unpublished later.
        if (! $inProgress) {
            abort_unless($this->enrollments->canAccessExercise($user, $exercise), 404);
        }

        $attempt = null;
        $expired = false;
        if ($inProgress) {
            if ($this->exercises->attemptExpired($exercise, $inProgress)) {
                $inProgress->update(['status' => 'expired', 'submitted_at' => now()]);
                $expired = true;
            } else {
                $attempt = $inProgress;
            }
        }
        // GET never creates an attempt. Every exercise requires an explicit start POST.
        $needsStart = ! $attempt && ! $expired;

        $displayExercise = $exercise->load('course');
        if ($attempt) {
            $displayExercise = $this->exercises->exerciseForAttempt($attempt);
            $displayExercise->setRelation('course', $exercise->course);
        }
        $questions = $attempt
            ? $this->exercises->questionsForAttempt($attempt)
            : $displayExercise->questions()->get();

        $attempts = ExerciseAttempt::query()->where('exercise_id', $exercise->id)->where('user_id', $user->id)
            ->whereNotIn('status', ['in_progress'])->latest()->limit(10)->get();

        return view('student.exercises.show', [
            'exercise' => $displayExercise,
            'questions' => $questions,
            'attempts' => $attempts,
            'attempt' => $attempt,
            'expired' => $expired,
            'needsStart' => $needsStart,
        ]);
    }

    public function start(Request $request, Exercise $exercise)
    {
        if (! feature_enabled('courses')) {
            abort(404);
        }
        abort_unless($this->enrollments->canAccessExercise($request->user(), $exercise), 404);

        $attempt = $this->exercises->startAttempt($request->user(), $exercise);

        return redirect()->route('exercises.show', $exercise->slug)->with('status', __('Saved.'))->with('started_attempt', $attempt->id);
    }

    public function submit(Request $request, Exercise $exercise)
    {
        if (! feature_enabled('courses')) {
            abort(404);
        }
        $user = $request->user();
        $attemptId = (int) $request->input('attempt_id', 0);
        // Submitting an owned attempt uses its snapshot authorization; starting new work needs current access.
        $ownedAttempt = $attemptId > 0 && ExerciseAttempt::query()
            ->whereKey($attemptId)->where('user_id', $user->id)->where('exercise_id', $exercise->id)->exists();
        if (! $ownedAttempt) {
            abort_unless($this->enrollments->canAccessExercise($user, $exercise), 404);
        }
        $data = $request->validate([
            'answers' => ['nullable', 'array'],
            'answers.*' => ['nullable', 'string', 'max:5000'],
            'attempt_id' => ['required', 'integer'],
        ]);
        $outcome = $this->exercises->submit($user, $exercise, $data['answers'] ?? [], (int) $data['attempt_id']);
        $attempt = $outcome['attempt'];

        return redirect()->route('exercises.result', $attempt)->with('status', ! empty($outcome['already']) ? __('This attempt was already submitted.') : __('Saved.'));
    }

    public function result(Request $request, ExerciseAttempt $attempt)
    {
        if (! feature_enabled('courses')) {
            abort(404);
        }
        $user = $request->user();
        $attempt->load('exercise.course');
        $currentExercise = $attempt->exercise;
        $isGrader = $user->isAdmin()
            || ($user->isTeacher() && $currentExercise && ($currentExercise->course?->teacher_id === $user->id || $currentExercise->created_by === $user->id));
        abort_unless($attempt->user_id === $user->id || $isGrader, 403);

        $revealAnswers = $isGrader || ($attempt->status === 'graded' && ! $attempt->needs_manual_grading);
        $displayExercise = $this->exercises->exerciseForAttempt($attempt);
        $displayExercise->setRelation('course', $currentExercise?->course);
        $attempt->setRelation('exercise', $displayExercise);

        return view('student.exercises.result', [
            'attempt' => $attempt,
            'questions' => $this->exercises->questionsForAttempt($attempt),
            'revealAnswers' => $revealAnswers,
        ]);
    }
}
