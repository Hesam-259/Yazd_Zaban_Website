<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Payment\PaymentManager;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        return view('student.orders', [
            'orders' => Order::query()->where('user_id', $request->user()->id)->latest()->paginate(15),
        ]);
    }

    public function show(Request $request, Order $order)
    {
        abort_unless($order->user_id === $request->user()->id || $request->user()->isAdmin(), 403);

        return view('student.order', [
            'order' => $order->load(['payments', 'refunds', 'coupon']),
            'paymentConfigured' => app(PaymentManager::class)->isConfigured(),
        ]);
    }
}
