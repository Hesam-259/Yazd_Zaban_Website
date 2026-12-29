<?php

namespace App\Console\Commands;

use App\Services\OtpService;
use Illuminate\Console\Command;

class DeliverOtp extends Command
{
    protected $signature = 'otp:deliver {--limit=50}';

    protected $description = 'Retry pending or failed OTP SMS deliveries with bounded attempts';

    public function handle(OtpService $otp): int
    {
        $count = $otp->retryDeliveries(max(1, (int) $this->option('limit')));
        $this->info("Processed {$count} OTP delivery attempt(s).");

        return self::SUCCESS;
    }
}
