<?php

namespace App\Services\Payment;

use App\Exceptions\PaymentException;

class PaymentManager
{
    public function gateway(?string $name = null): PaymentGateway
    {
        $name = $name ?: (string) config('yazd.payment.gateway', 'unconfigured');

        if ($name === 'test' && ! app()->environment('testing')) {
            throw new PaymentException(__('payment.not_configured'));
        }

        return match ($name) {
            'zarinpal' => new ZarinpalGateway(
                config('yazd.payment.zarinpal.merchant_id'),
                (bool) config('yazd.payment.zarinpal.sandbox', false),
                config('yazd.payment.zarinpal.callback_url') ?: route('payments.callback', ['gateway' => 'zarinpal']),
            ),
            'test' => new TestGateway,
            default => new UnconfiguredGateway,
        };
    }

    public function isConfigured(?string $name = null): bool
    {
        return $this->gateway($name)->isConfigured();
    }
}
