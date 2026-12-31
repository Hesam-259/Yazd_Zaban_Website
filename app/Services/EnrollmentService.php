<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentCycle;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class EnrollmentService
{
    public function __construct(private CertificateService $certificates) {}

    public function enroll(User $user, Course $course, string $source = 'free', ?int $orderId = null): Enrollment
    {
        return DB::transaction(function () use ($user, $course, $source, $orderId) {
            // Global lock order: user -> course -> enrollment -> cycle.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $enrollment = Enrollment::query()
                ->where('user_id', $user->id)
                ->where('course_id', $lockedCourse->id)
                ->lockForUpdate()
                ->first();

            if (! $enrollment) {
                try {
                    $enrollment = Enrollment::create([
                        'user_id' => $user->id,
                        'course_id' => $lockedCourse->id,
                        'source' => $source,
                        'status' => 'active',
                        'enrolled_at' => now(),
                        'cycle_started_at' => now(),
                    ]);
                } catch (QueryException) {
                    $enrollment = Enrollment::query()
                        ->where('user_id', $user->id)
                        ->where('course_id', $lockedCourse->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                }
                $cycle = $this->createCycle($enrollment, $source, $orderId);
                $enrollment->update(['current_cycle_id' => $cycle->id]);

                return $enrollment->refresh();
            }

            if ($enrollment->status === 'active') {
                if (! $enrollment->current_cycle_id) {
                    $cycle = $this->createCycle($enrollment, $source, $orderId);
                    $enrollment->update(['current_cycle_id' => $cycle->id]);
                }

                return $enrollment->refresh();
            }

            $wasRevoked = $enrollment->status === 'revoked';
            $enrollment->update([
                'status' => 'active',
                'source' => $source,
                'enrolled_at' => now(),
                'cycle_started_at' => now(),
                'completed_at' => null,
            ]);
            $cycle = $this->createCycle($enrollment, $source, $orderId);
            $enrollment->update(['current_cycle_id' => $cycle->id]);
            if ($wasRevoked) {
                AuditService::log('enrollment.reactivate', $enrollment, [
                    'user_id' => $user->id, 'course_id' => $lockedCourse->id, 'source' => $source, 'cycle_id' => $cycle->id,
                ]);
            }

            return $enrollment->refresh();
        });
    }

    private function createCycle(Enrollment $enrollment, string $source, ?int $orderId = null): EnrollmentCycle
    {
        $course = Course::query()->findOrFail($enrollment->course_id);

        return EnrollmentCycle::create([
            'enrollment_id' => $enrollment->id,
            'user_id' => $enrollment->user_id,
            'course_id' => $enrollment->course_id,
            'source' => $source,
            'status' => 'active',
            'started_at' => now(),
            'order_id' => $orderId,
        ] + $this->snapshotForCourse($course));
    }

    /** @return array<string, mixed> */
    public function snapshotForCourse(Course $course): array
    {
        $lessons = Lesson::query()->where('course_id', $course->id)->orderBy('id')->get(['id', 'duration_minutes']);
        $lessonIds = $lessons->pluck('id')->map(fn ($id) => (int) $id)->all();
        $durations = [];
        foreach ($lessons as $lesson) {
            $durations[(string) $lesson->id] = max(0, (int) $lesson->duration_minutes * 60);
        }
        $exerciseIds = Exercise::query()->where('course_id', $course->id)->where('is_published', true)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $policy = [
            'completion_min_watch_percent' => max(1, min(100, (int) $course->completion_min_watch_percent)),
            'completion_require_exercises' => (bool) $course->completion_require_exercises,
            'certificate_enabled' => (bool) $course->certificate_enabled,
            'lesson_durations' => $durations,
        ];
        $version = hash('sha256', json_encode([
            'lessons' => $lessonIds,
            'exercises' => $exerciseIds,
            'policy' => $policy,
        ]));

        return [
            'curriculum_version' => $version,
            'required_lesson_ids' => $lessonIds,
            'required_exercise_ids' => $exerciseIds,
            'completion_policy' => $policy,
            'completion_min_watch_percent' => $policy['completion_min_watch_percent'],
            'completion_require_exercises' => $policy['completion_require_exercises'],
        ];
    }

    /** @return int[] */
    private function cycleLessonIds(EnrollmentCycle $cycle, Course $course): array
    {
        if ($cycle->curriculum_version) {
            return $cycle->requiredLessonIds();
        }

        return Lesson::query()->where('course_id', $course->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return int[] */
    private function cycleExerciseIds(EnrollmentCycle $cycle, Course $course): array
    {
        if ($cycle->curriculum_version) {
            return $cycle->requiredExerciseIds();
        }

        return Exercise::query()->where('course_id', $course->id)->where('is_published', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Revoke access (e.g. after a full refund). History and certificates stay, certificates become revoked. */
    public function revoke(User $user, Course $course): void
    {
        DB::transaction(function () use ($user, $course) {
            // Same lock order as certificate issuance: user -> course -> enrollment -> cycle -> certificates.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            Course::query()->whereKey($course->id)->lockForUpdate()->first();
            $enrollment = Enrollment::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->lockForUpdate()
                ->first();
            if ($enrollment) {
                $enrollment->update(['status' => 'revoked']);
                if ($enrollment->current_cycle_id) {
                    EnrollmentCycle::query()->whereKey($enrollment->current_cycle_id)->whereNull('ended_at')
                        ->update(['status' => 'revoked', 'ended_at' => now()]);
                    // Close active attempts in the revoked cycle. History is preserved.
                    ExerciseAttempt::query()
                        ->where('user_id', $user->id)
                        ->where('cycle_id', $enrollment->current_cycle_id)
                        ->where('status', 'in_progress')
                        ->update(['status' => 'expired', 'submitted_at' => now()]);
                }
            }
            $certificates = Certificate::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->whereNull('revoked_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($certificates as $certificate) {
                $certificate->update(['revoked_at' => now(), 'revocation_reason' => 'Enrollment revoked']);
            }
            AuditService::log('enrollment.revoke', $enrollment, ['user_id' => $user->id, 'course_id' => $course->id]);
        });
    }

    public function hasAccess(?User $user, Course $course): bool
    {
        if (! $user) {
            return false;
        }
        if (! $user->is_active) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if ($user->isTeacher() && (int) $course->teacher_id === (int) $user->id) {
            return true;
        }

        return Enrollment::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', 'active')
            ->exists();
    }

    public function canAccessExercise(?User $user, Exercise $exercise): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if (! $exercise->is_published) {
            return false;
        }
        if (! $exercise->course_id) {
            return true;
        }
        $course = $exercise->course;
        if (! $course) {
            return false;
        }
        if ($user->isTeacher() && (int) $course->teacher_id === (int) $user->id) {
            return true;
        }
        if ($course->status === 'archived') {
            return $this->hasAccess($user, $course);
        }
        if (! $course->isPublished()) {
            return false;
        }

        return $this->hasAccess($user, $course);
    }

    public function enrollmentFor(User $user, Course $course): ?Enrollment
    {
        return Enrollment::query()->where('user_id', $user->id)->where('course_id', $course->id)->first();
    }

    public function activeEnrollment(User $user, Course $course): ?Enrollment
    {
        return Enrollment::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', 'active')
            ->first();
    }

    public function activeCycle(User $user, Course $course): ?EnrollmentCycle
    {
        $enrollment = $this->activeEnrollment($user, $course);
        if (! $enrollment) {
            return null;
        }
        if (! $enrollment->current_cycle_id) {
            return DB::transaction(function () use ($enrollment) {
                $locked = Enrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();
                if (! $locked) {
                    return null;
                }
                if ($locked->current_cycle_id) {
                    return EnrollmentCycle::query()->whereKey($locked->current_cycle_id)->first();
                }
                $course = Course::query()->findOrFail($locked->course_id);
                $cycle = EnrollmentCycle::create([
                    'enrollment_id' => $locked->id,
                    'user_id' => $locked->user_id,
                    'course_id' => $locked->course_id,
                    'source' => $locked->source ?? 'free',
                    'status' => $locked->completed_at ? 'completed' : 'active',
                    'started_at' => $locked->cycle_started_at ?? $locked->enrolled_at ?? now(),
                    'completed_at' => $locked->completed_at,
                ] + $this->snapshotForCourse($course));
                $locked->update(['current_cycle_id' => $cycle->id]);

                return $cycle;
            });
        }

        return EnrollmentCycle::query()->whereKey($enrollment->current_cycle_id)->first();
    }

    /** @return array{total:int, completed:int, percent:int, cycle_id:?int} */
    public function progressSummary(User $user, Course $course): array
    {
        $cycle = $this->activeCycle($user, $course);
        $lessonIds = $cycle ? collect($this->cycleLessonIds($cycle, $course)) : Lesson::query()->where('course_id', $course->id)->pluck('id');
        $total = $lessonIds->count();
        $completed = 0;
        if ($cycle) {
            $completed = LessonProgress::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->where('cycle_id', $cycle->id)
                ->whereIn('lesson_id', $lessonIds)
                ->whereNotNull('completed_at')
                ->distinct('lesson_id')
                ->count('lesson_id');
        }
        $percent = $total > 0 ? (int) floor(min($completed, $total) / $total * 100) : 0;

        return ['total' => $total, 'completed' => $completed, 'percent' => $percent, 'cycle_id' => $cycle?->id];
    }

    public function meetsCompletionRules(User $user, Course $course): bool
    {
        $cycle = $this->activeCycle($user, $course);
        if (! $cycle) {
            return false;
        }
        $summary = $this->progressSummary($user, $course);
        if ($summary['total'] === 0 || $summary['completed'] < $summary['total']) {
            return false;
        }
        $requireExercises = $cycle->curriculum_version
            ? (bool) ($cycle->completion_require_exercises ?? ($cycle->completion_policy['completion_require_exercises'] ?? false))
            : (bool) $course->completion_require_exercises;
        if ($requireExercises) {
            $exerciseIds = $this->cycleExerciseIds($cycle, $course);
            foreach ($exerciseIds as $exerciseId) {
                $best = ExerciseAttempt::query()
                    ->where('exercise_id', $exerciseId)
                    ->where('user_id', $user->id)
                    ->where('cycle_id', $cycle->id)
                    ->where('status', 'graded')
                    ->whereNotNull('score')
                    ->orderByDesc('score')
                    ->first();
                $attemptPassed = $best && (float) $best->max_score > 0
                    && ((float) $best->score / (float) $best->max_score) >= 0.6;
                // Writing, speaking and pronunciation tasks are stored as manual submissions.
                $submissionPassed = Submission::query()
                    ->where('exercise_id', $exerciseId)
                    ->where('user_id', $user->id)
                    ->where('course_id', $course->id)
                    ->where('cycle_id', $cycle->id)
                    ->where('status', 'graded')
                    ->whereNotNull('score')
                    ->where('score', '>=', 60)
                    ->exists();
                if (! $attemptPassed && ! $submissionPassed) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Record lesson progress for the active enrollment cycle.
     * Credited time is capped by real server elapsed time. The grace value is applied only
     * on the first report for a cycle; later reports get no new grace, so request frequency
     * cannot multiply credited watch time. Preview progress has no cycle and never counts later.
     */
    public function recordProgress(User $user, Course $course, Lesson $lesson, int $watchedSeconds, int $lastPosition, bool $explicitComplete): LessonProgress
    {
        $durationSeconds = max(0, (int) $lesson->duration_minutes * 60);
        $isMedia = in_array($lesson->type, ['video', 'audio'], true);
        $grace = max(0, (int) config('yazd.progress.grace_seconds', 5));
        $result = DB::transaction(function () use ($user, $course, $lesson, $watchedSeconds, $lastPosition, $explicitComplete, $durationSeconds, $isMedia, $grace) {
            // Global lock order: user -> course -> lesson -> enrollment -> cycle -> progress.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            $enrollment = Enrollment::query()
                ->where('user_id', $user->id)
                ->where('course_id', $lockedCourse->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            $cycle = null;
            if ($enrollment) {
                if (! $enrollment->current_cycle_id) {
                    $cycle = EnrollmentCycle::create([
                        'enrollment_id' => $enrollment->id,
                        'user_id' => $enrollment->user_id,
                        'course_id' => $enrollment->course_id,
                        'source' => $enrollment->source ?? 'free',
                        'status' => 'active',
                        'started_at' => $enrollment->cycle_started_at ?? $enrollment->enrolled_at ?? now(),
                        'completed_at' => $enrollment->completed_at,
                    ] + $this->snapshotForCourse($lockedCourse));
                    $enrollment->update(['current_cycle_id' => $cycle->id]);
                } else {
                    $cycle = EnrollmentCycle::query()->whereKey($enrollment->current_cycle_id)->lockForUpdate()->first();
                }
            }
            $cycleId = $cycle?->id;
            $policy = is_array($cycle?->completion_policy) ? $cycle->completion_policy : [];
            if (isset($policy['lesson_durations'][(string) $lesson->id])) {
                $durationSeconds = max(0, (int) $policy['lesson_durations'][(string) $lesson->id]);
            }
            $thresholdPercent = max(1, min(100, (int) ($cycle?->completion_min_watch_percent ?? $lockedCourse->completion_min_watch_percent)));

            $query = LessonProgress::query()
                ->where('user_id', $user->id)
                ->where('lesson_id', $lesson->id);
            $cycleId ? $query->where('cycle_id', $cycleId) : $query->whereNull('cycle_id');
            $progress = $query->lockForUpdate()->first();

            if (! $progress) {
                try {
                    $progress = LessonProgress::create([
                        'user_id' => $user->id,
                        'lesson_id' => $lesson->id,
                        'course_id' => $lockedCourse->id,
                        'cycle_id' => $cycleId,
                        'watched_seconds' => 0,
                        'last_position_seconds' => 0,
                    ]);
                } catch (QueryException) {
                    $query = LessonProgress::query()->where('user_id', $user->id)->where('lesson_id', $lesson->id);
                    $cycleId ? $query->where('cycle_id', $cycleId) : $query->whereNull('cycle_id');
                    $progress = $query->lockForUpdate()->firstOrFail();
                }
            }

            $previous = (int) $progress->watched_seconds;
            $now = now();
            if ($progress->last_activity_at) {
                $elapsed = max(0, $now->getTimestamp() - $progress->last_activity_at->getTimestamp());
                $allowedIncrease = $elapsed;
            } else {
                // First report in this cycle may use the grace value once.
                $allowedIncrease = $grace;
            }

            $requested = max(0, $watchedSeconds);
            if ($durationSeconds > 0) {
                $requested = min($requested, $durationSeconds);
            }
            $increase = min(max(0, $requested - $previous), $allowedIncrease);
            $newWatched = min($previous + $increase, $durationSeconds > 0 ? $durationSeconds : max($previous, $requested));
            $progress->watched_seconds = max($previous, $newWatched);
            $progress->last_activity_at = $now;

            $position = $lastPosition > 0 ? $lastPosition : (int) $progress->last_position_seconds;
            if ($durationSeconds > 0) {
                $position = min($position, $durationSeconds);
            }
            $progress->last_position_seconds = max(0, $position);

            if (! $progress->completed_at) {
                if ($isMedia) {
                    // Zero-duration media has no reliable watch threshold; it cannot auto-complete.
                    if ($durationSeconds > 0) {
                        $needed = (int) ceil($durationSeconds * $thresholdPercent / 100);
                        if ($progress->watched_seconds >= $needed) {
                            $progress->completed_at = $now;
                        }
                    }
                } elseif ($explicitComplete) {
                    $progress->completed_at = $now;
                }
            }

            $progress->save();

            return ['progress' => $progress, 'cycle_id' => $cycleId];
        });

        $progress = $result['progress'];
        if ($progress->completed_at && $result['cycle_id']) {
            $this->refreshCompletion($user, $course);
        }

        return $progress->refresh();
    }

    public function refreshCompletion(User $user, Course $course): ?Enrollment
    {
        $newlyCompleted = false;
        $meetsCompletion = false;
        $enrollment = DB::transaction(function () use ($user, $course, &$newlyCompleted, &$meetsCompletion) {
            // Global lock order: user -> course -> enrollment -> cycle.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            Course::query()->whereKey($course->id)->lockForUpdate()->first();
            $enrollment = Enrollment::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            if (! $enrollment || ! $enrollment->current_cycle_id) {
                return null;
            }
            $cycle = EnrollmentCycle::query()->whereKey($enrollment->current_cycle_id)->lockForUpdate()->first();
            if (! $cycle) {
                return $enrollment;
            }
            $meets = $this->meetsCompletionRules($user, $course);
            $meetsCompletion = $meets;
            if (! $meets) {
                // A regrade can turn a passing manual submission into a failing one.
                if ($enrollment->completed_at || $cycle->completed_at) {
                    $enrollment->update(['completed_at' => null]);
                    $cycle->update(['completed_at' => null, 'status' => 'active']);
                    Certificate::query()
                        ->where('user_id', $user->id)
                        ->where('course_id', $course->id)
                        ->where('cycle_id', $cycle->id)
                        ->whereNull('revoked_at')
                        ->update(['revoked_at' => now(), 'revocation_reason' => 'Completion requirements no longer met']);
                    AuditService::log('enrollment.completion_revoked', $enrollment, ['cycle_id' => $cycle->id, 'reason' => 'requirements_no_longer_met']);
                }

                return $enrollment;
            }
            if (! $enrollment->completed_at || ! $cycle->completed_at) {
                $now = now();
                $cycle->update(['completed_at' => $cycle->completed_at ?? $now, 'status' => 'completed']);
                $enrollment->update(['completed_at' => $enrollment->completed_at ?? $now]);
                $newlyCompleted = true;
            }

            return $enrollment;
        });

        if ($meetsCompletion && $enrollment) {
            $this->certificates->issueIfEligible($user, $course);
        }

        return $enrollment;
    }

    public function activateCoursePurchase(User $user, Course $course, int $orderId): Enrollment
    {
        return DB::transaction(function () use ($user, $course, $orderId) {
            return $this->enroll($user, $course, 'purchase', $orderId);
        });
    }
}
