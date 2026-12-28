<?php

namespace App\Services\Payment;

use App\Exceptions\PaymentException;
use App\Models\Order;

class UnconfiguredGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'unconfigured';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function initiate(Order $order): array
    {
        throw new PaymentException(__('payment.not_configured'));
    }

    public function verify(Order $order, array $callback, ?string $expectedAuthority = null): PaymentResult
    {
        return new PaymentResult(false, null, __('payment.not_configured'));
    }
}
