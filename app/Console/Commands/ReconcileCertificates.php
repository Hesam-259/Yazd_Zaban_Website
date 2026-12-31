<?php

namespace App\Console\Commands;

use App\Models\Enrollment;
use App\Services\CertificateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReconcileCertificates extends Command
{
    protected $signature = 'certificates:reconcile {--limit=500 : Maximum completed enrollments to inspect}';

    protected $description = 'Issue missing certificates for completed cycles when the frozen cycle policy allows it';

    public function handle(CertificateService $certificates): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $issued = 0;
        $failed = 0;

        Enrollment::query()
            ->where('status', 'active')
            ->whereNotNull('completed_at')
            ->with(['user', 'course'])
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (Enrollment $enrollment) use ($certificates, &$issued, &$failed) {
                if (! $enrollment->user || ! $enrollment->course) {
                    return;
                }
                try {
                    $before = $enrollment->user->certificates()->count();
                    $certificates->issueIfEligible($enrollment->user, $enrollment->course);
                    if ($enrollment->user->certificates()->count() > $before) {
                        $issued++;
                    }
                } catch (Throwable $e) {
                    $failed++;
                    Log::error('certificate.reconcile_failed', [
                        'user_id' => $enrollment->user_id,
                        'course_id' => $enrollment->course_id,
                        'error' => get_class($e),
                    ]);
                }
            });

        $this->info("Certificate reconciliation complete: {$issued} issued, {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
