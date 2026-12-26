<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Services\PaymentService;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(private PaymentService $payments) {}

    public function payOrder(Request $request, Order $order)
    {
        abort_unless($order->user_id === $request->user()->id, 403);
        try {
            $init = $this->payments->startPayment($order);

            return redirect()->away($init['redirect_url']);
        } catch (PaymentException $e) {
            return redirect()->route('orders.show', $order)->withErrors(['payment' => $e->getMessage()]);
        }
    }

    public function callback(Request $request, string $gateway)
    {
        try {
            $order = $this->payments->handleCallback($gateway, $request->query());
        } catch (PaymentException $e) {
            return redirect()->route('orders.index')->withErrors(['payment' => $e->getMessage()]);
        } catch (\Throwable) {
            return redirect()->route('orders.index')->withErrors(['payment' => __('payment.invalid_callback')]);
        }

        $message = $order->status === 'paid' ? __('payment.paid') : __('payment.failed');
        if ($request->user() && ($request->user()->id === $order->user_id || $request->user()->isAdmin())) {
            return redirect()->route('orders.show', $order)->with($order->status === 'paid' ? 'status' : 'error', $message);
        }

        return redirect()->route('login')->with('status', $message);
    }
}
