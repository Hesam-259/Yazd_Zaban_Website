<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CertificateService
{
    /** Issue a certificate only when the current enrollment cycle is actually complete. */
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

        return DB::transaction(function () use ($user, $course) {
            Enrollment::query()->where('user_id', $user->id)->where('course_id', $course->id)->lockForUpdate()->first();
            $existing = Certificate::query()->where('user_id', $user->id)->where('course_id', $course->id)
                ->whereNull('revoked_at')->first();
            if ($existing) {
                return $existing;
            }

            // A revoked certificate stays as a historical row. A new completion gets a new row
            // and a new code, so old verification codes stay visibly revoked.
            $certificate = Certificate::create([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'code' => $this->newCode(),
                'issued_at' => now(),
            ]);
            AuditService::log('certificate.issue', $certificate, ['user_id' => $user->id, 'course_id' => $course->id]);

            return $certificate;
        });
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
