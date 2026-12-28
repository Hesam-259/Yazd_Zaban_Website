<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Support\Str;

class CertificateService
{
    /** Issue a certificate only when the enrollment is actually complete. */
    public function issueIfEligible(User $user, Course $course): ?Certificate
    {
        if (! feature_enabled('certificates')) {
            return null;
        }
        $enrollment = Enrollment::query()->where('user_id', $user->id)->where('course_id', $course->id)->where('status', 'active')->first();
        if (! $enrollment || ! $enrollment->completed_at) {
            return null;
        }
        if (! $course->certificate_enabled) {
            return null;
        }

        $existing = Certificate::query()->where('user_id', $user->id)->where('course_id', $course->id)->first();
        if ($existing) {
            if ($existing->revoked_at === null) {
                return $existing;
            }
            // Repurchase and fresh completion: never revive the old code. Reissue the row
            // with a new code and new issue date so the old revoked record is not presented as valid.
            $existing->update([
                'code' => $this->newCode(),
                'issued_at' => now(),
                'revoked_at' => null,
                'revocation_reason' => null,
            ]);
            AuditService::log('certificate.reissue', $existing, ['user_id' => $user->id, 'course_id' => $course->id]);

            return $existing->refresh();
        }

        $certificate = Certificate::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'code' => $this->newCode(),
            'issued_at' => now(),
        ]);
        AuditService::log('certificate.issue', $certificate, ['user_id' => $user->id, 'course_id' => $course->id]);

        return $certificate;
    }

    public function newCode(): string
    {
        do {
            $code = 'YZ-'.now()->format('Y').'-'.strtoupper(Str::random(8));
        } while (Certificate::where('code', $code)->exists());

        return $code;
    }

    public function findValid(string $code): ?Certificate
    {
        $certificate = Certificate::with(['user', 'course'])->where('code', strtoupper(trim($code)))->first();

        return $certificate && $certificate->isValid() ? $certificate : null;
    }
}
