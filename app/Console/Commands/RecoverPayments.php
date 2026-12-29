<?php

namespace App\Console\Commands;

use App\Services\PaymentService;
use Illuminate\Console\Command;

class RecoverPayments extends Command
{
    protected $signature = 'payments:recover {--limit=50}';

    protected $description = 'Retry abandoned payment verifications, mark exhausted attempts for reconciliation and notify administrators';

    public function handle(PaymentService $payments): int
    {
        $processed = $payments->recoverStaleVerifications(max(1, (int) $this->option('limit')));
        $this->info("Processed {$processed} payment verification attempt(s).");

        return self::SUCCESS;
    }
}
