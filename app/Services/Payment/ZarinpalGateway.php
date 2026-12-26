<?php

namespace App\Services\Payment;

use App\Exceptions\PaymentException;
use App\Models\Order;
use Illuminate\Support\Facades\Http;

/**
 * Zarinpal REST API v4 integration.
 * Requires a real merchant ID in config/yazd.php (ZARINPAL_MERCHANT_ID).
 * No payment is ever marked successful from the browser redirect alone.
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

    public function initiate(Order $order): array
    {
        if (! $this->isConfigured()) {
            throw new PaymentException(__('payment.not_configured'));
        }
        $response = Http::timeout(20)->acceptJson()->post($this->baseUrl().'/pg/v4/payment/request.json', [
            'merchant_id' => $this->merchantId,
            'amount' => $order->total_amount,
            'currency' => config('yazd.payment.currency', 'IRR'),
            'description' => $order->description,
            'callback_url' => $this->callbackUrl,
            'metadata' => ['order_id' => $order->id],
        ]);
        $authority = $response->json('data.authority');
        $code = (int) $response->json('data.code');
        if (! $response->successful() || $code !== 100 || ! $authority) {
            throw new PaymentException(__('payment.init_failed'));
        }

        return [
            'redirect_url' => $this->baseUrl().'/pg/StartPay/'.$authority,
            'authority' => $authority,
        ];
    }

    public function verify(Order $order, array $callback): PaymentResult
    {
        if (! $this->isConfigured()) {
            return new PaymentResult(false, null, __('payment.not_configured'));
        }
        $authority = (string) ($callback['Authority'] ?? $callback['authority'] ?? '');
        $status = (string) ($callback['Status'] ?? $callback['status'] ?? '');
        if ($authority === '' || $status !== 'OK' || ! hash_equals((string) $order->authority, $authority)) {
            return new PaymentResult(false, null, __('payment.not_verified'), ['callback' => $callback]);
        }
        $response = Http::timeout(20)->acceptJson()->post($this->baseUrl().'/pg/v4/payment/verify.json', [
            'merchant_id' => $this->merchantId,
            'amount' => $order->total_amount,
            'authority' => $authority,
        ]);
        $code = (int) $response->json('data.code');
        $refId = $response->json('data.ref_id');
        $ok = $response->successful() && in_array($code, [100, 101], true);

        // Code 101 means the payment was already verified: treat as idempotent success.
        return new PaymentResult($ok, $ok ? (string) $refId : null, $ok ? null : __('payment.verify_failed'), ['response' => $response->json()]);
    }
}
