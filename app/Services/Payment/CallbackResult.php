<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\Payment;

/** Structured callback result: the exact payment attempt and its order. */
class CallbackResult
{
    public function __construct(
        public Order $order,
        public Payment $payment,
        public string $state = 'finalized',
    ) {}
}
