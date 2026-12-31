<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentCycle;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CertificateService
{
    /**
     * Issue a certificate only when the active enrollment, its active cycle and its
     * completion rules are still valid after the locks are held. A concurrent refund
     * (revoke) uses the same lock order and is serialized with this method.
     */
    public function issueIfEligible(User $user, Course $course): ?Certificate
    {
        if (! feature_enabled('certificates')) {
            return null;
        }

        $certificate = DB::transaction(function () use ($user, $course) {
            // Global lock order: user -> course -> enrollment -> cycle -> certificates.
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();
            $lockedCourse = Course::query()->whereKey($course->id)->lockForUpdate()->first();
            if (! $lockedUser || ! $lockedCourse || ! $lockedUser->is_active) {
                return null;
            }
            $enrollment = Enrollment::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->lockForUpdate()
                ->first();
            if (! $enrollment || $enrollment->status !== 'active' || ! $enrollment->completed_at) {
                return null;
            }
            if ((int) $enrollment->user_id !== (int) $lockedUser->id || (int) $enrollment->course_id !== (int) $lockedCourse->id) {
                return null;
            }
            $cycle = $this->lockedCycle($enrollment);
            if (! $cycle || ! in_array($cycle->status, ['active', 'completed'], true) || ! $cycle->completed_at) {
                return null;
            }
            // The certificate policy is frozen when the cycle starts. A later live course
            // setting change must not alter an existing cycle.
            $policy = is_array($cycle->completion_policy) ? $cycle->completion_policy : [];
            $certificateEnabled = array_key_exists('certificate_enabled', $policy)
                ? (bool) $policy['certificate_enabled']
                : (bool) $lockedCourse->certificate_enabled;
            if (! $certificateEnabled) {
                return null;
            }
            if (! app(EnrollmentService::class)->meetsCompletionRules($lockedUser, $lockedCourse)) {
                return null;
            }

            // Exactly one certificate row per cycle. A revoked row blocks automatic reissue
            // in the same cycle; only a new completed cycle can issue a new certificate.
            $existing = Certificate::query()
                ->where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->where('cycle_id', $cycle->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing->revoked_at ? null : $existing;
            }

            // A revoked certificate stays as a historical row. A new completion gets a new row
            // and a new code, so old verification codes stay visibly revoked.
            $certificate = Certificate::create([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'cycle_id' => $cycle->id,
                'code' => $this->newCode(),
                'issued_at' => now(),
            ]);
            AuditService::log('certificate.issue', $certificate, [
                'user_id' => $user->id, 'course_id' => $course->id, 'cycle_id' => $cycle->id,
            ]);

            return $certificate;
        });

        return $certificate;
    }

    private function lockedCycle(Enrollment $enrollment): ?EnrollmentCycle
    {
        if (! $enrollment->current_cycle_id) {
            $course = Course::query()->find($enrollment->course_id);
            $cycle = EnrollmentCycle::create([
                'enrollment_id' => $enrollment->id,
                'user_id' => $enrollment->user_id,
                'course_id' => $enrollment->course_id,
                'source' => $enrollment->source ?? 'free',
                'status' => 'completed',
                'started_at' => $enrollment->cycle_started_at ?? $enrollment->enrolled_at ?? now(),
                'completed_at' => $enrollment->completed_at,
            ] + ($course ? app(EnrollmentService::class)->snapshotForCourse($course) : []));
            $enrollment->update(['current_cycle_id' => $cycle->id]);

            return $cycle;
        }

        return EnrollmentCycle::query()->whereKey($enrollment->current_cycle_id)->lockForUpdate()->first();
    }

    public function newCode(): string
    {
        do {
            $code = 'YZ-'.now()->format('Y').'-'.strtoupper(Str::random(12));
        } while (Certificate::where('code', $code)->exists());

        return $code;
    }

    public function findValid(string $code): ?Certificate
    {
        $certificate = Certificate::with(['user', 'course'])->where('code', strtoupper(trim($code)))->first();

        return $certificate && $certificate->isValid() ? $certificate : null;
    }
}
