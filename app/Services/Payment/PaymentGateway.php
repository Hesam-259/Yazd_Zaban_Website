<?php

namespace App\Services\Payment;

use App\Models\Order;

interface PaymentGateway
{
    public function name(): string;

    public function isConfigured(): bool;

    /** @return array{redirect_url:string, authority:string} */
    public function initiate(Order $order): array;

    /**
     * Verify a payment with the gateway server-to-server. Never trust the redirect alone.
     *
     * @param  array<string, mixed>  $callback
     * @param  string|null  $expectedAuthority  the authority of the payment attempt being verified
     */
    public function verify(Order $order, array $callback, ?string $expectedAuthority = null): PaymentResult;
}
