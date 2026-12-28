<?php

namespace App\Services;

use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExerciseService
{
    /** Start or resume an in-progress attempt. The timer and question order bind to this row. */
    public function startAttempt(User $user, Exercise $exercise): ExerciseAttempt
    {
        return DB::transaction(function () use ($user, $exercise) {
            // Serialize starts for the same exercise, then lock the learner row. This prevents
            // two tabs from creating two in-progress attempts for the same user/exercise.
            Exercise::query()->lockForUpdate()->findOrFail($exercise->id);
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $active = ExerciseAttempt::query()
                ->where('exercise_id', $exercise->id)
                ->where('user_id', $user->id)
                ->where('status', 'in_progress')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($active) {
                if (! $this->attemptExpired($exercise, $active)) {
                    return $active;
                }
                $active->update(['status' => 'expired', 'submitted_at' => now()]);
            }

            $questionIds = $exercise->questions()->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($exercise->randomized) {
                shuffle($questionIds);
            }

            return ExerciseAttempt::create([
                'exercise_id' => $exercise->id,
                'user_id' => $user->id,
                'question_order' => $questionIds,
                'max_score' => (float) $exercise->questions()->sum('points'),
                'status' => 'in_progress',
                'started_at' => now(),
            ]);
        });
    }

    public function attemptExpired(Exercise $exercise, ExerciseAttempt $attempt): bool
    {
        $limit = (int) ($exercise->time_limit_minutes ?? 0);
        if ($limit <= 0) {
            return false;
        }
        if (! $attempt->started_at) {
            return true;
        }

        return $attempt->started_at->copy()->addMinutes($limit)->isPast();
    }

    /** Grade objective answers and flag subjective ones for teacher review. */
    public function submit(User $user, Exercise $exercise, array $answers, ?int $attemptId = null): ExerciseAttempt
    {
        $questions = $exercise->questions()->get();
        $allowedIds = $questions->pluck('id')->map(fn ($id) => (string) $id)->all();
        $cleanAnswers = [];

        foreach ($answers as $questionId => $value) {
            if (! in_array((string) $questionId, $allowedIds, true)) {
                throw ValidationException::withMessages(['answers' => __('One or more answers do not belong to this exercise.')]);
            }
            if ($value !== null && ! is_scalar($value)) {
                throw ValidationException::withMessages(['answers' => __('Invalid answer format.')]);
            }
            $string = $value === null ? null : (string) $value;
            if ($string !== null && mb_strlen($string) > 5000) {
                throw ValidationException::withMessages(['answers' => __('One or more answers are too long.')]);
            }
            $cleanAnswers[(int) $questionId] = $string;
        }

        $autoScore = 0.0;
        $maxScore = 0.0;
        $needsManual = false;
        $details = [];

        foreach ($questions as $question) {
            $maxScore += (float) $question->points;
            $given = $cleanAnswers[$question->id] ?? null;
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

        $outcome = DB::transaction(function () use ($user, $exercise, $attemptId, $autoScore, $maxScore, $needsManual, $details) {
            $attempt = null;
            if ($attemptId) {
                $attempt = ExerciseAttempt::query()
                    ->where('user_id', $user->id)
                    ->where('exercise_id', $exercise->id)
                    ->lockForUpdate()
                    ->find($attemptId);
                if (! $attempt) {
                    throw ValidationException::withMessages(['attempt_id' => __('This attempt does not belong to this exercise.')]);
                }
            }

            if ($attempt) {
                if ($attempt->status !== 'in_progress') {
                    throw ValidationException::withMessages(['attempt_id' => __('This attempt is already finalized and cannot be changed.')]);
                }
                if ((int) $exercise->time_limit_minutes > 0 && $this->attemptExpired($exercise, $attempt)) {
                    $attempt->update(['status' => 'expired', 'submitted_at' => now()]);

                    return ['expired' => true];
                }
            } else {
                if ((int) $exercise->time_limit_minutes > 0) {
                    throw ValidationException::withMessages(['attempt_id' => __('Start the exercise before you submit answers.')]);
                }
                $attempt = new ExerciseAttempt([
                    'exercise_id' => $exercise->id,
                    'user_id' => $user->id,
                    'started_at' => now(),
                    'status' => 'in_progress',
                ]);
            }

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

            return ['attempt' => $attempt->refresh()];
        });

        if (! empty($outcome['expired'])) {
            throw ValidationException::withMessages(['attempt_id' => __('The time limit for this attempt has ended.')]);
        }

        $attempt = $outcome['attempt'];
        if ($attempt->status === 'graded' && $attempt->exercise && $attempt->exercise->course_id) {
            app(EnrollmentService::class)->refreshCompletion($user, $attempt->exercise->course);
        }

        return $attempt;
    }

    /** Manual grading by an authorized teacher or administrator. Graded attempts are immutable. */
    public function gradeAttempt(ExerciseAttempt $attempt, User $grader, float $score, ?string $feedback): ExerciseAttempt
    {
        return DB::transaction(function () use ($attempt, $grader, $score, $feedback) {
            $locked = ExerciseAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($locked->status === 'graded') {
                throw ValidationException::withMessages(['score' => __('This attempt is already graded.')]);
            }
            if ($locked->status !== 'submitted' || ! $locked->needs_manual_grading) {
                throw ValidationException::withMessages(['score' => __('This attempt is not waiting for manual grading.')]);
            }
            $max = (float) $locked->max_score;
            if ($score < 0 || $score > $max) {
                throw ValidationException::withMessages(['score' => __('Score must be between 0 and :max.', ['max' => $max])]);
            }

            $locked->update([
                'score' => $score,
                'feedback' => $feedback,
                'status' => 'graded',
                'needs_manual_grading' => false,
                'graded_by' => $grader->id,
                'graded_at' => now(),
            ]);

            $locked->load('exercise');
            if ($locked->exercise && $locked->exercise->course_id) {
                app(EnrollmentService::class)->refreshCompletion($locked->user, $locked->exercise->course);
            }
            AuditService::log('exercise.attempt.grade', $locked, ['score' => $score, 'grader_id' => $grader->id]);

            return $locked->refresh();
        });
    }

    public function checkObjective(Question $question, mixed $given): bool
    {
        if ($given === null || ! is_scalar($given)) {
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
