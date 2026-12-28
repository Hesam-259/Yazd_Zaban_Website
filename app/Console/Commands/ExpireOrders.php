<?php

namespace App\Console\Commands;

use App\Services\PaymentService;
use Illuminate\Console\Command;

class ExpireOrders extends Command
{
    protected $signature = 'orders:expire';

    protected $description = 'Expire unpaid orders and payment attempts, release seat/coupon holds and promote waitlists';

    public function handle(PaymentService $payments): int
    {
        $count = $payments->expirePendingOrders();
        $this->info("Expired {$count} pending order(s).");

        return self::SUCCESS;
    }
}
