<?php

namespace App\Console\Commands;

use App\Models\Enrollment;
use App\Services\CertificateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReconcileCertificates extends Command
{
    protected $signature = 'certificates:reconcile {--chunk=500 : Rows inspected per database chunk} {--limit=0 : Maximum records this run (0 = all)}';

    protected $description = 'Issue missing certificates for completed cycles when the frozen cycle policy allows it';

    public function handle(CertificateService $certificates): int
    {
        $chunk = max(1, min(2000, (int) $this->option('chunk')));
        $limit = max(0, (int) $this->option('limit'));
        $scanned = 0;
        $issued = 0;
        $failed = 0;

        Enrollment::query()
            ->where('status', 'active')
            ->whereNotNull('completed_at')
            ->with(['user', 'course'])
            ->chunkById($chunk, function ($enrollments) use ($certificates, $limit, &$scanned, &$issued, &$failed) {
                foreach ($enrollments as $enrollment) {
                    $scanned++;
                    if ($enrollment->user && $enrollment->course) {
                        try {
                            $before = $enrollment->user->certificates()
                                ->where('course_id', $enrollment->course_id)
                                ->where('cycle_id', $enrollment->current_cycle_id)
                                ->count();
                            $certificate = $certificates->issueIfEligible($enrollment->user, $enrollment->course);
                            if ($certificate && $before === 0) {
                                $issued++;
                            }
                        } catch (Throwable $e) {
                            $failed++;
                            Log::error('certificate.reconcile_failed', [
                                'user_id' => $enrollment->user_id,
                                'course_id' => $enrollment->course_id,
                                'enrollment_id' => $enrollment->id,
                                'error' => get_class($e),
                            ]);
                        }
                    }
                    if ($limit > 0 && $scanned >= $limit) {
                        return false;
                    }
                }

                return true;
            });

        Log::info('certificate.reconcile_report', compact('scanned', 'issued', 'failed'));
        $this->info("Certificate reconciliation complete: {$scanned} scanned, {$issued} issued, {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
