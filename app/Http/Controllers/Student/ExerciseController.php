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
        $query = Exercise::query()->where('is_published', true)->with('course');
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
        abort_unless($exercise->is_published || $request->user()->hasRole('admin'), 404);
        $questions = $exercise->questions()->get();
        if ($exercise->randomized) {
            $questions = $questions->shuffle()->values();
        }
        $attempts = ExerciseAttempt::query()->where('exercise_id', $exercise->id)->where('user_id', $request->user()->id)->latest()->limit(10)->get();

        return view('student.exercises.show', [
            'exercise' => $exercise->load('course'),
            'questions' => $questions,
            'attempts' => $attempts,
        ]);
    }

    public function submit(Request $request, Exercise $exercise)
    {
        abort_unless($exercise->is_published, 404);
        $data = $request->validate([
            'answers' => ['nullable', 'array'],
            'attempt_id' => ['nullable', 'integer'],
        ]);
        $attempt = $this->exercises->submit($request->user(), $exercise, $data['answers'] ?? [], isset($data['attempt_id']) ? (int) $data['attempt_id'] : null);

        return redirect()->route('exercises.result', $attempt)->with('status', __('Saved.'));
    }

    public function result(Request $request, ExerciseAttempt $attempt)
    {
        $user = $request->user();
        abort_unless($attempt->user_id === $user->id || $user->isAdmin() || ($user->isTeacher() && $attempt->exercise->course?->teacher_id === $user->id), 403);

        return view('student.exercises.result', [
            'attempt' => $attempt->load('exercise'),
            'questions' => $attempt->exercise->questions()->get(),
        ]);
    }
}
