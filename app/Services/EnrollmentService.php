<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class EnrollmentService
{
    public function __construct(private CertificateService $certificates) {}

    public function enroll(User $user, Course $course, string $source = 'free'): Enrollment
    {
        return DB::transaction(function () use ($user, $course, $source) {
            $enrollment = Enrollment::query()->firstOrCreate(
                ['user_id' => $user->id, 'course_id' => $course->id],
                ['source' => $source, 'status' => 'active', 'enrolled_at' => now(), 'cycle_started_at' => now()],
            );

            if ($enrollment->status !== 'active') {
                $wasRevoked = $enrollment->status === 'revoked';
                $enrollment->update([
                    'status' => 'active',
                    'source' => $source,
                    'enrolled_at' => now(),
                    // Keep old progress and attempts as academic history. A new cycle starts now.
                    'cycle_started_at' => now(),
                    'completed_at' => $wasRevoked ? null : $enrollment->completed_at,
                ]);
                if ($wasRevoked) {
                    AuditService::log('enrollment.reactivate', $enrollment, ['user_id' => $user->id, 'course_id' => $course->id, 'source' => $source]);
                }
            }

            return $enrollment->refresh();
        });
    }

    /** Revoke access (e.g. after a full refund). Existing progress and certificates are revoked too. */
    public function revoke(User $user, Course $course): void
    {
        Enrollment::query()->where('user_id', $user->id)->where('course_id', $course->id)
            ->update(['status' => 'revoked']);
        Certificate::query()->where('user_id', $user->id)->where('course_id', $course->id)
            ->whereNull('revoked_at')->update(['revoked_at' => now(), 'revocation_reason' => 'Enrollment revoked']);
        AuditService::log('enrollment.revoke', null, ['user_id' => $user->id, 'course_id' => $course->id]);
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
        if ($user->isTeacher() && $course->teacher_id === $user->id) {
            return true;
        }

        return Enrollment::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', 'active')
            ->exists();
    }

    /**
     * Exercise access rules:
     * - admin / teacher of the course: allowed
     * - exercise without a course (standalone): any authenticated active user
     * - exercise in a course: requires course access (enrollment or teacher/admin)
     * - exercises in unpublished courses are hidden from non-admins
     */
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
            // Existing active enrollments keep access to archived courses. Other visitors do not.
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

    /** @return array{total:int, completed:int, percent:int} */
    public function progressSummary(User $user, Course $course): array
    {
        $total = Lesson::query()->where('course_id', $course->id)->count();
        $cutoff = $this->enrollmentFor($user, $course)?->cycle_started_at;
        $completed = LessonProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->whereNotNull('completed_at')
            ->when($cutoff, fn ($q) => $q->where('completed_at', '>=', $cutoff))
            ->count();
        $percent = $total > 0 ? (int) floor($completed / $total * 100) : 0;

        return ['total' => $total, 'completed' => $completed, 'percent' => $percent];
    }

    public function meetsCompletionRules(User $user, Course $course): bool
    {
        $summary = $this->progressSummary($user, $course);
        if ($summary['total'] === 0 || $summary['completed'] < $summary['total']) {
            return false;
        }
        if ($course->completion_require_exercises) {
            $cutoff = $this->enrollmentFor($user, $course)?->cycle_started_at;
            $exerciseIds = Exercise::query()->where('course_id', $course->id)->where('is_published', true)->pluck('id');
            foreach ($exerciseIds as $exerciseId) {
                // Only a genuinely graded attempt from the current enrollment cycle can satisfy
                // completion. Old attempts are preserved but do not count after repurchase.
                $best = ExerciseAttempt::query()
                    ->where('exercise_id', $exerciseId)
                    ->where('user_id', $user->id)
                    ->where('status', 'graded')
                    ->whereNotNull('score')
                    ->when($cutoff, fn ($q) => $q->where('submitted_at', '>=', $cutoff))
                    ->orderByDesc('score')
                    ->first();
                if (! $best || (float) $best->max_score <= 0 || ((float) $best->score / (float) $best->max_score) < 0.6) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Record lesson progress. The client cannot jump progress forward:
     * the server caps any increase to the elapsed wall-clock time since the previous
     * report (plus a small grace value). Completion still uses server rules:
     * - video/audio: watched time >= course min_watch_percent of lesson duration
     * - text/pdf: explicit complete action
     */
    public function recordProgress(User $user, Course $course, Lesson $lesson, int $watchedSeconds, int $lastPosition, bool $explicitComplete): LessonProgress
    {
        $durationSeconds = (int) $lesson->duration_minutes * 60;
        $isMedia = in_array($lesson->type, ['video', 'audio'], true) && $durationSeconds > 0;
        $grace = max(0, (int) config('yazd.progress.grace_seconds', 5));

        return DB::transaction(function () use ($user, $course, $lesson, $watchedSeconds, $lastPosition, $explicitComplete, $durationSeconds, $isMedia, $grace) {
            $progress = LessonProgress::query()
                ->where('user_id', $user->id)
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->first();
            if (! $progress) {
                try {
                    $progress = LessonProgress::create([
                        'user_id' => $user->id,
                        'lesson_id' => $lesson->id,
                        'course_id' => $course->id,
                        'watched_seconds' => 0,
                        'last_position_seconds' => 0,
                    ]);
                } catch (QueryException) {
                    // Another request created the same progress row first (unique user/lesson).
                    $progress = LessonProgress::query()
                        ->where('user_id', $user->id)
                        ->where('lesson_id', $lesson->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                }
            }
            $progress->course_id = $course->id;

            $previous = (int) $progress->watched_seconds;
            $now = now();
            if ($progress->exists && $progress->last_activity_at) {
                $elapsed = max(0, (int) $progress->last_activity_at->diffInSeconds($now, true));
                $allowedIncrease = $elapsed + $grace;
            } else {
                // First report: only the small grace window is allowed.
                $allowedIncrease = $grace;
            }

            $requested = max(0, $watchedSeconds);
            if ($requested < 0) {
                $requested = 0;
            }
            if ($isMedia) {
                $requested = min($requested, $durationSeconds);
            }
            $increase = min(max(0, $requested - $previous), $allowedIncrease);
            $newWatched = min($previous + $increase, $isMedia ? $durationSeconds : max($previous, $requested));
            $progress->watched_seconds = max($previous, $newWatched);
            $progress->last_activity_at = $now;

            $position = $lastPosition > 0 ? $lastPosition : (int) $progress->last_position_seconds;
            if ($durationSeconds > 0) {
                $position = min($position, $durationSeconds);
            }
            $progress->last_position_seconds = max(0, $position);

            if (! $progress->completed_at) {
                $thresholdPercent = max(1, min(100, (int) $course->completion_min_watch_percent));
                if ($isMedia) {
                    $needed = (int) ceil($durationSeconds * $thresholdPercent / 100);
                    if ($progress->watched_seconds >= $needed) {
                        $progress->completed_at = $now;
                    }
                } elseif ($explicitComplete) {
                    $progress->completed_at = $now;
                }
            }

            $progress->save();
            if ($progress->completed_at) {
                $this->refreshCompletion($user, $course);
            }

            return $progress;
        });
    }

    public function refreshCompletion(User $user, Course $course): ?Enrollment
    {
        $enrollment = Enrollment::query()->where('user_id', $user->id)->where('course_id', $course->id)->where('status', 'active')->first();
        if (! $enrollment) {
            return null;
        }
        if ($enrollment->completed_at) {
            return $enrollment;
        }
        if ($this->meetsCompletionRules($user, $course)) {
            $enrollment->update(['completed_at' => now()]);
            $this->certificates->issueIfEligible($user, $course);
        }

        return $enrollment;
    }

    public function activateCoursePurchase(User $user, Course $course, int $orderId): Enrollment
    {
        return DB::transaction(function () use ($user, $course) {
            return $this->enroll($user, $course, 'purchase');
        });
    }
}
