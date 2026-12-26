<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class EnrollmentService
{
    public function __construct(private CertificateService $certificates) {}

    public function enroll(User $user, Course $course, string $source = 'free'): Enrollment
    {
        $enrollment = Enrollment::query()->firstOrCreate(
            ['user_id' => $user->id, 'course_id' => $course->id],
            ['source' => $source, 'status' => 'active', 'enrolled_at' => now()],
        );

        if ($enrollment->status !== 'active') {
            $enrollment->update(['status' => 'active']);
        }

        return $enrollment;
    }

    public function hasAccess(?User $user, Course $course): bool
    {
        if (! $user) {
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

    public function enrollmentFor(User $user, Course $course): ?Enrollment
    {
        return Enrollment::query()->where('user_id', $user->id)->where('course_id', $course->id)->first();
    }

    /** @return array{total:int, completed:int, percent:int} */
    public function progressSummary(User $user, Course $course): array
    {
        $total = Lesson::query()->where('course_id', $course->id)->count();
        $completed = LessonProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->whereNotNull('completed_at')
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
            $exerciseIds = Exercise::query()->where('course_id', $course->id)->where('is_published', true)->pluck('id');
            foreach ($exerciseIds as $exerciseId) {
                $best = ExerciseAttempt::query()
                    ->where('exercise_id', $exerciseId)
                    ->where('user_id', $user->id)
                    ->where(function ($q) {
                        $q->where('status', 'graded')->orWhereNotNull('submitted_at');
                    })
                    ->orderByDesc('score')
                    ->first();
                if (! $best || ($best->status !== 'submitted' && $best->max_score > 0 && ($best->score / $best->max_score) < 0.6)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Record lesson progress. Completion uses server-side rules:
     * - video/audio: watched time >= course min_watch_percent of lesson duration
     * - text/pdf: explicit complete action
     * Opening a lesson never completes it.
     */
    public function recordProgress(User $user, Course $course, Lesson $lesson, int $watchedSeconds, int $lastPosition, bool $explicitComplete): LessonProgress
    {
        $progress = LessonProgress::query()->firstOrNew(['user_id' => $user->id, 'lesson_id' => $lesson->id]);
        $progress->course_id = $course->id;
        $watchedSeconds = max(0, $watchedSeconds);
        $progress->watched_seconds = max((int) $progress->watched_seconds, $watchedSeconds);
        $progress->last_position_seconds = $lastPosition > 0 ? $lastPosition : (int) $progress->last_position_seconds;

        if (! $progress->completed_at) {
            $durationSeconds = (int) $lesson->duration_minutes * 60;
            $thresholdPercent = max(1, min(100, (int) $course->completion_min_watch_percent));
            $isMedia = in_array($lesson->type, ['video', 'audio'], true) && $durationSeconds > 0;

            if ($isMedia) {
                $needed = (int) ceil($durationSeconds * $thresholdPercent / 100);
                if ($progress->watched_seconds >= $needed) {
                    $progress->completed_at = now();
                }
            } elseif ($explicitComplete) {
                $progress->completed_at = now();
            }
        }

        $progress->save();
        $this->refreshCompletion($user, $course);

        return $progress;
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
