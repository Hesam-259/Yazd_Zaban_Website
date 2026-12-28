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
        abort_unless($this->enrollments->canAccessExercise($request->user(), $exercise), 404);
        $user = $request->user();
        $attempt = null;
        $expired = false;

        $inProgress = ExerciseAttempt::query()->where('exercise_id', $exercise->id)->where('user_id', $user->id)
            ->where('status', 'in_progress')->latest('id')->first();

        if ($inProgress) {
            if ($this->exercises->attemptExpired($exercise, $inProgress)) {
                $inProgress->update(['status' => 'expired', 'submitted_at' => now()]);
                $expired = true;
            } else {
                $attempt = $inProgress;
            }
        }
        // GET never creates an attempt. Starting a new attempt requires an explicit POST.
        $needsStart = ! $attempt && ! $expired && ((int) $exercise->time_limit_minutes > 0 || $exercise->randomized);

        $questions = $exercise->questions()->get();
        $order = $attempt?->question_order;
        if (is_array($order) && $order) {
            $questions = $questions->sortBy(fn ($q) => array_search((int) $q->id, $order, true) === false ? PHP_INT_MAX : array_search((int) $q->id, $order, true))->values();
        }

        $attempts = ExerciseAttempt::query()->where('exercise_id', $exercise->id)->where('user_id', $user->id)
            ->whereNotIn('status', ['in_progress'])->latest()->limit(10)->get();

        return view('student.exercises.show', [
            'exercise' => $exercise->load('course'),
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
        abort_unless($this->enrollments->canAccessExercise($request->user(), $exercise), 404);
        $data = $request->validate([
            'answers' => ['nullable', 'array'],
            'answers.*' => ['nullable', 'string', 'max:5000'],
            'attempt_id' => ['nullable', 'integer'],
        ]);
        $attempt = $this->exercises->submit($request->user(), $exercise, $data['answers'] ?? [], isset($data['attempt_id']) ? (int) $data['attempt_id'] : null);

        return redirect()->route('exercises.result', $attempt)->with('status', __('Saved.'));
    }

    public function result(Request $request, ExerciseAttempt $attempt)
    {
        if (! feature_enabled('courses')) {
            abort(404);
        }
        $user = $request->user();
        $exercise = $attempt->exercise;
        $isGrader = $user->isAdmin()
            || ($user->isTeacher() && $exercise && ($exercise->course?->teacher_id === $user->id || $exercise->created_by === $user->id));
        abort_unless($attempt->user_id === $user->id || $isGrader, 403);

        $revealAnswers = $isGrader || ($attempt->status === 'graded' && ! $attempt->needs_manual_grading);

        return view('student.exercises.result', [
            'attempt' => $attempt->load('exercise'),
            'questions' => $attempt->exercise->questions()->get(),
            'revealAnswers' => $revealAnswers,
        ]);
    }
}
