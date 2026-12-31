<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\AuditService;
use App\Services\PaymentService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(private PaymentService $payments) {}

    public function index(Request $request)
    {
        $query = Order::query()->with('user');
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($b) => $b->where('description', 'like', "%{$q}%")->orWhere('reference', 'like', "%{$q}%")->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")));
        }
        if (in_array($request->input('status'), Order::STATUSES, true)) {
            $query->where('status', $request->input('status'));
        }

        return view('admin.orders.index', ['orders' => $query->latest()->paginate(20)->withQueryString()]);
    }

    public function show(Order $order)
    {
        return view('admin.orders.show', [
            'order' => $order->load(['user', 'payments', 'refunds.requester', 'coupon']),
            'refundable' => $order->refundableAmount(),
        ]);
    }

    public function refund(Request $request, Order $order)
    {
        $remaining = max(1, $order->refundableAmount());
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:'.$remaining],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        try {
            $refund = $this->payments->requestRefund($order, (int) $data['amount'], $data['reason'], $order->user, $request->user());
        } catch (PaymentException $e) {
            return back()->withErrors(['refund' => $e->getMessage()]);
        }
        AuditService::log('admin.refund.request', $refund, ['order_id' => $order->id, 'amount' => $data['amount']]);

        return back()->with('status', __('Saved.'));
    }

    public function refunds()
    {
        return view('admin.orders.refunds', ['refunds' => Refund::with(['order.user', 'requester'])->latest()->paginate(20)]);
    }

    public function updateRefund(Request $request, Refund $refund)
    {
        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', Refund::STATUSES)],
            'reference' => ['nullable', 'string', 'max:191', 'required_if:status,processed'],
        ], [
            'reference.required_if' => __('A payment gateway refund reference is required before marking a refund as processed.'),
        ]);
        try {
            $updated = $this->payments->updateRefund($refund, $data['status'], $request->user(), $data['reference'] ?? null);
        } catch (PaymentException $e) {
            return back()->withErrors(['refund' => $e->getMessage()]);
        }
        AuditService::log('admin.refund.update', $updated, $data);

        return back()->with('status', __('Saved.'));
    }

    public function reconcile(Request $request, Order $order, Payment $payment)
    {
        abort_unless((int) $payment->order_id === (int) $order->id, 404);
        $data = $request->validate([
            'decision' => ['required', 'in:verify,release'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        try {
            $this->payments->resolveReconciliation($payment, $request->user(), $data['decision'], $data['reason']);
        } catch (PaymentException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        return back()->with('status', __('Saved.'));
    }
}
