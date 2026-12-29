<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExerciseService
{
    /** Start or resume an in-progress attempt with an immutable content snapshot. */
    public function startAttempt(User $user, Exercise $exercise): ExerciseAttempt
    {
        return DB::transaction(function () use ($user, $exercise) {
            // Global lock order: user -> exercise -> attempt.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $lockedExercise = Exercise::query()->lockForUpdate()->findOrFail($exercise->id);
            $active = ExerciseAttempt::query()
                ->where('exercise_id', $lockedExercise->id)
                ->where('user_id', $user->id)
                ->where('status', 'in_progress')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($active) {
                if (! $this->attemptExpired($lockedExercise, $active)) {
                    return $active;
                }
                $active->update(['status' => 'expired', 'submitted_at' => now()]);
            }

            $questions = $this->snapshotQuestions($lockedExercise);
            $questionIds = array_map(fn ($q) => (int) $q['id'], $questions);
            if ($lockedExercise->randomized) {
                shuffle($questionIds);
            }

            return ExerciseAttempt::create([
                'exercise_id' => $lockedExercise->id,
                'user_id' => $user->id,
                'cycle_id' => $this->cycleIdFor($user, $lockedExercise),
                'question_order' => $questionIds,
                'question_snapshot' => $questions,
                'exercise_snapshot' => $this->snapshotExercise($lockedExercise),
                'content_version' => (int) ($lockedExercise->content_version ?: 1),
                'max_score' => (float) array_sum(array_map(fn ($q) => (float) $q['points'], $questions)),
                'status' => 'in_progress',
                'started_at' => now(),
            ]);
        });
    }

    private function cycleIdFor(User $user, Exercise $exercise): ?int
    {
        if (! $exercise->course_id) {
            return null;
        }
        $enrollment = Enrollment::query()
            ->where('user_id', $user->id)
            ->where('course_id', $exercise->course_id)
            ->where('status', 'active')
            ->first();
        if (! $enrollment) {
            return null;
        }

        return app(EnrollmentService::class)->activeCycle($user, $exercise->course)?->id;
    }

    /** @return array<int, array<string, mixed>> */
    public function snapshotQuestions(Exercise $exercise): array
    {
        return $exercise->questions()->get()->map(fn (Question $q) => [
            'id' => (int) $q->id,
            'type' => $q->type,
            'question' => $q->question,
            'image_path' => $q->image_path,
            'audio_url' => $q->audio_url,
            'options' => $q->options ?? [],
            'correct_answer' => $q->correct_answer,
            'explanation' => $q->explanation,
            'points' => (float) $q->points,
            'position' => (int) $q->position,
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function snapshotExercise(Exercise $exercise): array
    {
        return [
            'title' => $exercise->title,
            'type' => $exercise->type,
            'instructions' => $exercise->instructions,
            'passage' => $exercise->passage,
            'media_url' => $exercise->media_url,
            'time_limit_minutes' => $exercise->time_limit_minutes,
            'randomized' => (bool) $exercise->randomized,
            'content_version' => (int) ($exercise->content_version ?: 1),
        ];
    }

    public function attemptExpired(Exercise $exercise, ExerciseAttempt $attempt): bool
    {
        $snapshot = $attempt->exercise_snapshot ?? [];
        $limit = (int) ($snapshot['time_limit_minutes'] ?? $exercise->time_limit_minutes ?? 0);
        if ($limit <= 0) {
            return false;
        }
        if (! $attempt->started_at) {
            return true;
        }

        return $attempt->started_at->copy()->addMinutes($limit)->isPast();
    }

    /**
     * Finalize one explicit attempt. Grading uses the attempt snapshot, not current editable
     * questions. A repeated submit returns the original finalized attempt without changes.
     *
     * @return array{attempt:ExerciseAttempt, already?:bool, expired?:bool}
     */
    public function submit(User $user, Exercise $exercise, array $answers, ?int $attemptId = null): array
    {
        if (! $attemptId) {
            throw ValidationException::withMessages(['attempt_id' => __('Start the exercise before you submit answers.')]);
        }

        $outcome = DB::transaction(function () use ($user, $exercise, $answers, $attemptId) {
            // Global lock order: user -> exercise -> attempt.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $lockedExercise = Exercise::query()->lockForUpdate()->findOrFail($exercise->id);
            $attempt = ExerciseAttempt::query()
                ->where('id', $attemptId)
                ->where('user_id', $user->id)
                ->where('exercise_id', $lockedExercise->id)
                ->lockForUpdate()
                ->first();
            if (! $attempt) {
                throw ValidationException::withMessages(['attempt_id' => __('This attempt does not belong to this exercise.')]);
            }
            if ($attempt->status !== 'in_progress') {
                // Idempotent retry: return the original result; never create a second attempt.
                return ['attempt' => $attempt, 'already' => true];
            }
            if ((int) ($attempt->exercise_snapshot['time_limit_minutes'] ?? $lockedExercise->time_limit_minutes ?? 0) > 0
                && $this->attemptExpired($lockedExercise, $attempt)) {
                $attempt->update(['status' => 'expired', 'submitted_at' => now()]);

                return ['attempt' => $attempt, 'expired' => true];
            }

            $questions = is_array($attempt->question_snapshot) && $attempt->question_snapshot !== []
                ? $attempt->question_snapshot
                : $this->snapshotQuestions($lockedExercise);
            $exerciseSnapshot = is_array($attempt->exercise_snapshot) && $attempt->exercise_snapshot !== []
                ? $attempt->exercise_snapshot
                : $this->snapshotExercise($lockedExercise);

            $allowedIds = array_map(fn ($q) => (string) $q['id'], $questions);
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
                $points = (float) ($question['points'] ?? 0);
                $maxScore += $points;
                $given = $cleanAnswers[(int) $question['id']] ?? null;
                $details[(int) $question['id']] = ['given' => $given];
                if (! in_array($question['type'], ['multiple_choice', 'fill_blank', 'true_false'], true)) {
                    $needsManual = true;
                    $details[(int) $question['id']]['correct'] = null;

                    continue;
                }
                $correct = $this->checkObjectiveSnapshot($question, $given);
                $details[(int) $question['id']]['correct'] = $correct;
                if ($correct) {
                    $autoScore += $points;
                }
            }

            $attempt->fill([
                'answers' => $details,
                'question_snapshot' => $questions,
                'exercise_snapshot' => $exerciseSnapshot,
                'question_order' => $attempt->question_order ?: array_map(fn ($q) => (int) $q['id'], $questions),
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

        $attempt = $outcome['attempt'];
        if (! empty($outcome['expired'])) {
            throw ValidationException::withMessages(['attempt_id' => __('The time limit for this attempt has ended.')]);
        }
        if (empty($outcome['already']) && $attempt->status === 'graded') {
            $courseId = $attempt->exercise?->course_id;
            if ($courseId && $attempt->cycle_id) {
                app(EnrollmentService::class)->refreshCompletion($user, $attempt->exercise->course);
            }
        }

        return $outcome;
    }

    /** Manual grading by an authorized teacher or administrator. Graded attempts are immutable. */
    public function gradeAttempt(ExerciseAttempt $attempt, User $grader, float $score, ?string $feedback): ExerciseAttempt
    {
        $updated = DB::transaction(function () use ($attempt, $grader, $score, $feedback) {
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
            AuditService::log('exercise.attempt.grade', $locked, ['score' => $score, 'grader_id' => $grader->id]);

            return $locked->refresh();
        });

        $updated->load('exercise');
        if ($updated->exercise && $updated->exercise->course_id && $updated->cycle_id) {
            app(EnrollmentService::class)->refreshCompletion($updated->user, $updated->exercise->course);
        }

        return $updated;
    }

    /** @return Collection<int, Question> */
    public function questionsForAttempt(ExerciseAttempt $attempt)
    {
        $snapshot = $attempt->question_snapshot;
        if (! is_array($snapshot) || $snapshot === []) {
            $exercise = $attempt->exercise;
            $snapshot = $exercise ? $this->snapshotQuestions($exercise) : [];
        }
        $order = is_array($attempt->question_order) && $attempt->question_order ? $attempt->question_order : array_map(fn ($q) => (int) $q['id'], $snapshot);
        $questions = collect($snapshot)->map(function ($data) {
            $q = new Question([
                'type' => $data['type'] ?? 'multiple_choice',
                'question' => $data['question'] ?? '',
                'image_path' => $data['image_path'] ?? null,
                'audio_url' => $data['audio_url'] ?? null,
                'options' => $data['options'] ?? [],
                'correct_answer' => $data['correct_answer'] ?? null,
                'explanation' => $data['explanation'] ?? null,
                'points' => $data['points'] ?? 0,
                'position' => $data['position'] ?? 0,
            ]);
            $q->setAttribute('id', (int) ($data['id'] ?? 0));

            return $q;
        });
        if (is_array($order) && $order) {
            $questions = $questions->sortBy(fn ($q) => array_search((int) $q->id, array_map('intval', $order), true) === false ? PHP_INT_MAX : array_search((int) $q->id, array_map('intval', $order), true))->values();
        }

        return $questions;
    }

    public function checkObjective(Question $question, mixed $given): bool
    {
        return $this->checkObjectiveSnapshot([
            'type' => $question->type,
            'correct_answer' => $question->correct_answer,
        ], $given);
    }

    /** @param array<string, mixed> $question */
    public function checkObjectiveSnapshot(array $question, mixed $given): bool
    {
        if ($given === null || ! is_scalar($given)) {
            return false;
        }
        $type = $question['type'] ?? '';
        $correctAnswer = (string) ($question['correct_answer'] ?? '');
        if ($type === 'multiple_choice') {
            return trim((string) $given) === trim($correctAnswer);
        }
        if ($type === 'true_false') {
            $normalize = fn ($v) => strtolower(trim((string) $v));
            $map = ['true' => 'true', 'false' => 'false', '1' => 'true', '0' => 'false'];

            return ($map[$normalize($given)] ?? $normalize($given)) === ($map[$normalize($correctAnswer)] ?? $normalize($correctAnswer));
        }
        if ($type === 'fill_blank') {
            $normalize = fn ($v) => preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $v)));
            $alternatives = array_values(array_filter(array_map($normalize, explode('|', $correctAnswer)), fn ($v) => $v !== ''));

            return in_array($normalize($given), $alternatives, true);
        }

        return false;
    }
}
