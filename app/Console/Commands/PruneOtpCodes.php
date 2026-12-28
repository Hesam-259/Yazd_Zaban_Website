<?php

namespace App\Console\Commands;

use App\Models\OtpCode;
use Illuminate\Console\Command;

class PruneOtpCodes extends Command
{
    protected $signature = 'otp:prune';

    protected $description = 'Delete expired OTP codes older than one day';

    public function handle(): int
    {
        $deleted = OtpCode::query()->where('expires_at', '<', now()->subDay())->delete();
        $this->info("Deleted {$deleted} expired OTP code(s).");

        return self::SUCCESS;
    }
}
