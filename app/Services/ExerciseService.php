<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ExerciseService
{
    /** Start or resume an in-progress attempt with an immutable content snapshot. */
    public function startAttempt(User $user, Exercise $exercise): ExerciseAttempt
    {
        return DB::transaction(function () use ($user, $exercise) {
            // Global lock order: user -> exercise -> attempt.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $lockedExercise = Exercise::query()->with('course')->lockForUpdate()->findOrFail($exercise->id);
            $cycleId = $this->cycleIdFor($user, $lockedExercise);
            $activeQuery = ExerciseAttempt::query()
                ->where('exercise_id', $lockedExercise->id)
                ->where('user_id', $user->id)
                ->where('status', 'in_progress');
            $cycleId ? $activeQuery->where('cycle_id', $cycleId) : $activeQuery->whereNull('cycle_id');
            $active = $activeQuery->latest('id')->lockForUpdate()->first();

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
                'cycle_id' => $cycleId,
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

    public function cycleIdForUser(User $user, Exercise $exercise): ?int
    {
        return $this->cycleIdFor($user, $exercise);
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
    public function snapshotQuestions(Exercise $exercise, ?bool $allowExternalMedia = null): array
    {
        $allowExternalMedia ??= $this->allowsExternalMedia($exercise);

        return $exercise->questions()->get()->map(fn (Question $q) => [
            'id' => (int) $q->id,
            'type' => $q->type,
            'question' => $q->question,
            'image_path' => $q->image_path,
            'audio_url' => $q->audio_url,
            'image_media' => $this->snapshotMedia($q->image_path, $allowExternalMedia),
            'audio_media' => $this->snapshotMedia($q->audio_url, $allowExternalMedia),
            'options' => $q->options ?? [],
            'correct_answer' => $q->correct_answer,
            'explanation' => $q->explanation,
            'points' => (float) $q->points,
            'position' => (int) $q->position,
        ])->values()->all();
    }

    /**
     * Copy local question media to an immutable private path so later edits do not alter
     * an attempt. A required local snapshot that cannot be verified aborts attempt creation
     * instead of silently creating an attempt with missing media.
     */
    private function snapshotMedia(?string $value, bool $allowExternalMedia = true): ?array
    {
        if (! $value) {
            return null;
        }
        $raw = trim((string) $value);
        if (preg_match('#^(https?:)?//#i', $raw) || str_starts_with($raw, 'data:')) {
            if (! $allowExternalMedia) {
                throw ValidationException::withMessages(['media' => __('Paid exercise media must use protected private storage. Ask an administrator to replace the public external URL.')]);
            }

            return ['external' => $raw, 'path' => null];
        }
        $path = ltrim($raw, '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, 8);
        }
        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0") || ! preg_match('#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#', $path)) {
            throw ValidationException::withMessages(['media' => __('Exercise media has an invalid path. Ask an administrator to fix it before starting.')]);
        }
        $local = Storage::disk('local');
        $public = Storage::disk('public');
        $localExists = $local->exists($path);
        $publicExists = $public->exists($path);
        if (! $localExists && ! $publicExists) {
            throw ValidationException::withMessages(['media' => __('Exercise media is missing. Ask an administrator to upload it again before starting.')]);
        }
        if ($localExists && $publicExists) {
            $localHash = hash_file('sha256', $local->path($path));
            $publicHash = hash_file('sha256', $public->path($path));
            if ($localHash === false || $publicHash === false || ! hash_equals($localHash, $publicHash)) {
                throw ValidationException::withMessages(['media' => __('Public and private exercise media copies differ. Ask an administrator to resolve the conflict before starting.')]);
            }
        }
        $disk = $localExists ? 'local' : 'public';
        $temp = null;
        try {
            $sourceHash = hash_file('sha256', Storage::disk($disk)->path($path));
            if ($sourceHash === false) {
                throw new \RuntimeException('Cannot hash source media.');
            }
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $snapshotPath = 'attempt-media/'.$sourceHash.($extension ? '.'.$extension : '');
            $validExisting = Storage::disk('local')->exists($snapshotPath)
                && hash_file('sha256', Storage::disk('local')->path($snapshotPath)) === $sourceHash;
            if (! $validExisting) {
                // Replace a missing or corrupted snapshot through a verified temporary copy.
                $temp = $snapshotPath.'.tmp-'.bin2hex(random_bytes(6));
                $stream = Storage::disk($disk)->readStream($path);
                if (! is_resource($stream)) {
                    throw new \RuntimeException('Cannot read source media.');
                }
                try {
                    $written = Storage::disk('local')->writeStream($temp, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                if (! $written || ! Storage::disk('local')->exists($temp)
                    || hash_file('sha256', Storage::disk('local')->path($temp)) !== $sourceHash) {
                    throw new \RuntimeException('Snapshot verification failed.');
                }
                if (Storage::disk('local')->exists($snapshotPath)) {
                    Storage::disk('local')->delete($snapshotPath);
                }
                if (! Storage::disk('local')->move($temp, $snapshotPath)) {
                    throw new \RuntimeException('Cannot store snapshot.');
                }
                $temp = null;
            }
            if (! Storage::disk('local')->exists($snapshotPath)
                || hash_file('sha256', Storage::disk('local')->path($snapshotPath)) !== $sourceHash) {
                throw new \RuntimeException('Snapshot hash mismatch.');
            }

            return ['external' => null, 'path' => $snapshotPath, 'original' => $raw];
        } catch (\Throwable $e) {
            if ($temp && Storage::disk('local')->exists($temp)) {
                Storage::disk('local')->delete($temp);
            }
            Log::error('exercise.snapshot_failed', ['path' => $path, 'error' => get_class($e)]);

            throw ValidationException::withMessages(['media' => __('Exercise media could not be saved privately. Try again later or ask an administrator to check storage.')]);
        }
    }

    /** @return array<string, mixed> */
    public function snapshotExercise(Exercise $exercise): array
    {
        $allowExternalMedia = $this->allowsExternalMedia($exercise);

        return [
            'title' => $exercise->title,
            'slug' => $exercise->slug,
            'type' => $exercise->type,
            'level' => $exercise->level,
            'difficulty' => $exercise->difficulty,
            'instructions' => $exercise->instructions,
            'passage' => $exercise->passage,
            'media_url' => $exercise->media_url,
            'media_snapshot' => $this->snapshotMedia($exercise->media_url, $allowExternalMedia),
            'time_limit_minutes' => $exercise->time_limit_minutes,
            'randomized' => (bool) $exercise->randomized,
            'is_published' => (bool) $exercise->is_published,
            'course_id' => $exercise->course_id,
            'created_by' => $exercise->created_by,
            'content_version' => (int) ($exercise->content_version ?: 1),
        ];
    }

    private function allowsExternalMedia(Exercise $exercise): bool
    {
        $course = $exercise->course;

        return ! $course || (int) $course->finalPrice() <= 0;
    }

    /** Build a read-only Exercise model from the immutable attempt snapshot. */
    public function exerciseForAttempt(ExerciseAttempt $attempt): Exercise
    {
        $snapshot = is_array($attempt->exercise_snapshot) ? $attempt->exercise_snapshot : [];
        $current = $attempt->exercise?->loadMissing('course');
        $paidCourse = $current?->course && (int) $current->course->finalPrice() > 0;
        $mediaUrl = $snapshot['media_url'] ?? $current?->media_url;
        $mediaSnapshot = $snapshot['media_snapshot'] ?? null;
        if ($paidCourse && (($mediaUrl && preg_match('#^(https?:)?//#i', trim((string) $mediaUrl)))
            || (is_array($mediaSnapshot) && ! empty($mediaSnapshot['external'])))) {
            $mediaUrl = null;
            $mediaSnapshot = null;
        }
        $exercise = new Exercise;
        $exercise->setAttribute('id', (int) $attempt->exercise_id);
        $exercise->exists = true;
        $exercise->fill([
            'title' => $snapshot['title'] ?? $current?->title ?? __('Exercise'),
            'slug' => $current?->slug ?? $snapshot['slug'] ?? (string) $attempt->exercise_id,
            'type' => $snapshot['type'] ?? $current?->type ?? 'multiple_choice',
            'level' => $snapshot['level'] ?? $current?->level ?? 'B1',
            'difficulty' => $snapshot['difficulty'] ?? $current?->difficulty ?? 'medium',
            'instructions' => $snapshot['instructions'] ?? $current?->instructions,
            'passage' => $snapshot['passage'] ?? $current?->passage,
            'media_url' => $mediaUrl,
            'time_limit_minutes' => $snapshot['time_limit_minutes'] ?? $current?->time_limit_minutes,
            'randomized' => $snapshot['randomized'] ?? (bool) ($current?->randomized ?? false),
            'is_published' => $snapshot['is_published'] ?? (bool) ($current?->is_published ?? true),
            'course_id' => $snapshot['course_id'] ?? $current?->course_id,
            'created_by' => $snapshot['created_by'] ?? $current?->created_by,
            'content_version' => $snapshot['content_version'] ?? $attempt->content_version ?? 1,
        ]);
        $exercise->setAttribute('snapshot_media', $mediaSnapshot);
        if ($current && $current->relationLoaded('course')) {
            $exercise->setRelation('course', $current->course);
        }

        return $exercise;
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
        $legacy = ! is_array($snapshot) || $snapshot === [];
        $exercise = $attempt->exercise?->loadMissing('course');
        $paidCourse = $exercise?->course && (int) $exercise->course->finalPrice() > 0;
        if ($legacy) {
            $snapshot = $exercise ? $this->snapshotQuestions($exercise, true) : [];
        }
        $order = is_array($attempt->question_order) && $attempt->question_order ? $attempt->question_order : array_map(fn ($q) => (int) $q['id'], $snapshot);
        $questions = collect($snapshot)->map(function ($data) use ($legacy, $paidCourse) {
            $imagePath = $data['image_path'] ?? null;
            $audioUrl = $data['audio_url'] ?? null;
            $imageMedia = $data['image_media'] ?? null;
            $audioMedia = $data['audio_media'] ?? null;
            if ($paidCourse) {
                if (($imagePath && preg_match('#^(https?:)?//#i', trim((string) $imagePath)))
                    || (is_array($imageMedia) && ! empty($imageMedia['external']))) {
                    $imagePath = null;
                    $imageMedia = null;
                }
                if (($audioUrl && preg_match('#^(https?:)?//#i', trim((string) $audioUrl)))
                    || (is_array($audioMedia) && ! empty($audioMedia['external']))) {
                    $audioUrl = null;
                    $audioMedia = null;
                }
            }
            $q = new Question([
                'type' => $data['type'] ?? 'multiple_choice',
                'question' => $data['question'] ?? '',
                'image_path' => $imagePath,
                'audio_url' => $audioUrl,
                'options' => $data['options'] ?? [],
                'correct_answer' => $data['correct_answer'] ?? null,
                'explanation' => $data['explanation'] ?? null,
                'points' => $data['points'] ?? 0,
                'position' => $data['position'] ?? 0,
            ]);
            $q->setAttribute('id', (int) ($data['id'] ?? 0));
            $q->setAttribute('snapshot_image_media', $imageMedia);
            $q->setAttribute('snapshot_audio_media', $audioMedia);
            $q->setAttribute('legacy_snapshot', $legacy);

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
