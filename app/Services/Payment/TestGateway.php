<?php

namespace App\Services\Payment;

use App\Models\Order;

/**
 * Deterministic gateway used ONLY by the automated test suite.
 * PaymentManager refuses to load it outside APP_ENV=testing.
 */
class TestGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'test';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function initiate(Order $order): array
    {
        $authority = 'TEST-'.$order->id.'-'.bin2hex(random_bytes(4));

        return [
            'redirect_url' => route('payments.callback', ['gateway' => 'test', 'Authority' => $authority, 'Status' => 'OK']),
            'authority' => $authority,
        ];
    }

    public function verify(Order $order, array $callback, ?string $expectedAuthority = null): PaymentResult
    {
        $authority = (string) ($callback['Authority'] ?? '');
        $status = (string) ($callback['Status'] ?? '');
        $expected = $expectedAuthority ?? (string) $order->authority;
        if ($status !== 'OK' || ! hash_equals($expected, $authority)) {
            return new PaymentResult(false, null, 'Test payment was not approved.', ['callback' => $callback]);
        }

        return new PaymentResult(true, 'TESTREF-'.$order->id.'-'.substr($authority, -4), null, ['callback' => $callback]);
    }
}
