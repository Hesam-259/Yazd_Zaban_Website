<?php

namespace App\Services\Payment;

use App\Exceptions\PaymentException;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Zarinpal REST API v4 integration.
 * Requires a real merchant ID in config/yazd.php (ZARINPAL_MERCHANT_ID).
 * No payment is ever marked successful from the browser redirect alone.
 *
 * All order amounts are stored in Toman (base currency). Zarinpal v4 expects Rial (IRR),
 * so the conversion happens ONLY here, at the gateway boundary, on both request and verify.
 */
class ZarinpalGateway implements PaymentGateway
{
    public function __construct(
        private ?string $merchantId,
        private bool $sandbox = false,
        private ?string $callbackUrl = null,
    ) {}

    public function name(): string
    {
        return 'zarinpal';
    }

    public function isConfigured(): bool
    {
        return filled($this->merchantId) && filled($this->callbackUrl);
    }

    private function baseUrl(): string
    {
        return $this->sandbox ? 'https://sandbox.zarinpal.com' : 'https://payment.zarinpal.com';
    }

    /**
     * Convert the Toman order amount into Rial (the only currency this Zarinpal v4 driver sends).
     * An unsupported currency configuration is rejected instead of sending a mismatched amount.
     */
    public function gatewayAmount(Order $order): int
    {
        $currency = strtoupper((string) config('yazd.payment.currency', 'IRR'));
        if ($currency !== 'IRR') {
            throw new PaymentException(__('payment.not_configured'));
        }
        $factor = max(1, (int) config('yazd.payment.toman_to_rial', 10));

        return (int) $order->total_amount * $factor;
    }

    public function initiate(Order $order): array
    {
        if (! $this->isConfigured()) {
            throw new PaymentException(__('payment.not_configured'));
        }
        $amount = $this->gatewayAmount($order);
        $response = Http::timeout(20)->acceptJson()->post($this->baseUrl().'/pg/v4/payment/request.json', [
            'merchant_id' => $this->merchantId,
            'amount' => $amount,
            'currency' => 'IRR',
            'description' => $order->description,
            'callback_url' => $this->callbackUrl,
            'metadata' => ['order_id' => $order->id],
        ]);
        $authority = $response->json('data.authority');
        $code = (int) $response->json('data.code');
        if (! $response->successful() || $code !== 100 || ! $authority) {
            Log::warning('zarinpal.init_failed', ['order_id' => $order->id, 'code' => $code]);

            throw new PaymentException(__('payment.init_failed'));
        }

        Log::info('zarinpal.init', [
            'order_id' => $order->id,
            'authority' => $authority,
            'amount_toman' => (int) $order->total_amount,
            'gateway_amount' => $amount,
            'gateway_currency' => 'IRR',
        ]);

        return [
            'redirect_url' => $this->baseUrl().'/pg/StartPay/'.$authority,
            'authority' => $authority,
        ];
    }

    public function verify(Order $order, array $callback, ?string $expectedAuthority = null): PaymentResult
    {
        if (! $this->isConfigured()) {
            return new PaymentResult(false, null, __('payment.not_configured'));
        }
        $authority = (string) ($callback['Authority'] ?? $callback['authority'] ?? '');
        $status = (string) ($callback['Status'] ?? $callback['status'] ?? '');
        $expected = $expectedAuthority ?? (string) $order->authority;
        if ($authority === '' || $status !== 'OK' || ! hash_equals($expected, $authority)) {
            return new PaymentResult(false, null, __('payment.not_verified'), ['callback' => $callback]);
        }
        $amount = $this->gatewayAmount($order);
        $response = Http::timeout(20)->acceptJson()->post($this->baseUrl().'/pg/v4/payment/verify.json', [
            'merchant_id' => $this->merchantId,
            'amount' => $amount,
            'authority' => $authority,
        ]);
        $code = (int) $response->json('data.code');
        $refId = $response->json('data.ref_id');
        $ok = $response->successful() && in_array($code, [100, 101], true);

        Log::info('zarinpal.verify', [
            'order_id' => $order->id,
            'authority' => $authority,
            'amount_toman' => (int) $order->total_amount,
            'gateway_amount' => $amount,
            'gateway_currency' => 'IRR',
            'code' => $code,
            'ok' => $ok,
        ]);

        // Code 101 means the payment was already verified: treat as idempotent success.
        return new PaymentResult($ok, $ok ? (string) $refId : null, $ok ? null : __('payment.verify_failed'), ['response' => $response->json()]);
    }
}
