<?php

namespace App\Services;

use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ExerciseService
{
    /** Grade objective answers and flag subjective ones for teacher review. */
    public function submit(User $user, Exercise $exercise, array $answers, ?int $attemptId = null): ExerciseAttempt
    {
        $questions = $exercise->questions()->get();
        $autoScore = 0.0;
        $maxScore = 0.0;
        $needsManual = false;
        $details = [];

        foreach ($questions as $question) {
            $maxScore += (float) $question->points;
            $given = $answers[$question->id] ?? null;
            $details[$question->id] = ['given' => $given];

            if (! $question->isObjective()) {
                $needsManual = true;
                $details[$question->id]['correct'] = null;

                continue;
            }

            $correct = $this->checkObjective($question, $given);
            $details[$question->id]['correct'] = $correct;
            if ($correct) {
                $autoScore += (float) $question->points;
            }
        }

        return DB::transaction(function () use ($user, $exercise, $attemptId, $autoScore, $maxScore, $needsManual, $details) {
            $attempt = $attemptId
                ? ExerciseAttempt::query()->where('user_id', $user->id)->find($attemptId)
                : null;
            $attempt ??= new ExerciseAttempt(['exercise_id' => $exercise->id, 'user_id' => $user->id, 'started_at' => now()]);

            $attempt->fill([
                'answers' => $details,
                'score' => $needsManual ? null : $autoScore,
                'max_score' => $maxScore,
                'status' => $needsManual ? 'submitted' : 'graded',
                'needs_manual_grading' => $needsManual,
                'submitted_at' => now(),
                'graded_at' => $needsManual ? null : now(),
            ]);
            $attempt->save();

            return $attempt;
        });
    }

    public function checkObjective(Question $question, mixed $given): bool
    {
        if ($given === null) {
            return false;
        }
        if ($question->type === 'multiple_choice' || $question->type === 'true_false') {
            return trim((string) $given) === trim((string) $question->correct_answer);
        }
        if ($question->type === 'fill_blank') {
            $normalize = fn ($v) => preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $v)));

            $alternatives = array_map($normalize, explode('|', (string) $question->correct_answer));

            return in_array($normalize($given), $alternatives, true);
        }

        return false;
    }
}
