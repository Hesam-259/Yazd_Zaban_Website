<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\ExerciseAttempt;
use App\Services\ExerciseService;
use App\Services\NotificationService;
use Illuminate\Http\Request;

class ExerciseAttemptController extends Controller
{
    public function __construct(private ExerciseService $exercises) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $query = ExerciseAttempt::query()
            ->where('status', 'submitted')
            ->where('needs_manual_grading', true)
            ->with(['user', 'exercise.course'])
            ->latest('submitted_at');

        if (! $user->isAdmin()) {
            $query->where(function ($q) use ($user) {
                $q->whereHas('exercise.course', fn ($c) => $c->where('teacher_id', $user->id))
                    ->orWhereHas('exercise', fn ($e) => $e->where('created_by', $user->id));
            });
        }

        return view('teacher.exercise-attempts', ['attempts' => $query->paginate(15)]);
    }

    public function grade(Request $request, ExerciseAttempt $attempt)
    {
        $user = $request->user();
        $exercise = $attempt->exercise;
        $allowed = $user->isAdmin()
            || ($user->isTeacher() && $exercise && ($exercise->course?->teacher_id === $user->id || $exercise->created_by === $user->id));
        abort_unless($allowed, 403);

        $max = max(0, (float) $attempt->max_score);
        $data = $request->validate([
            'score' => ['required', 'numeric', 'min:0', 'max:'.$max],
            'feedback' => ['nullable', 'string', 'max:5000'],
        ]);

        $graded = $this->exercises->gradeAttempt($attempt, $user, (float) $data['score'], $data['feedback'] ?? null);
        app(NotificationService::class)->send(
            $graded->user,
            __('Your exercise was graded'),
            __('Your answer for :exercise was reviewed. Open the result to see your score and feedback.', ['exercise' => $exercise->title]),
            route('exercises.result', $graded),
        );

        return back()->with('status', __('Saved.'));
    }
}
