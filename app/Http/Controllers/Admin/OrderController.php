<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\Refund;
use App\Services\AuditService;
use App\Services\NotificationService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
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
        return view('admin.orders.show', ['order' => $order->load(['user', 'payments', 'refunds.requester', 'coupon'])]);
    }

    public function refund(Request $request, Order $order)
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:'.max(1, (int) $order->total_amount)],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        if ($order->status !== 'paid') {
            return back()->withErrors(['refund' => __('Only paid orders can be refunded.')]);
        }
        $refund = Refund::create([
            'order_id' => $order->id,
            'requested_by' => $order->user_id,
            'processed_by' => $request->user()->id,
            'amount' => $data['amount'],
            'reason' => $data['reason'],
            'status' => 'requested',
        ]);
        AuditService::log('admin.refund.request', $refund, ['order_id' => $order->id, 'amount' => $data['amount']]);

        return back()->with('status', __('Saved.'));
    }

    public function refunds()
    {
        return view('admin.orders.refunds', ['refunds' => Refund::with(['order.user', 'requester'])->latest()->paginate(20)]);
    }

    public function updateRefund(Request $request, Refund $refund)
    {
        $data = $request->validate(['status' => ['required', 'in:requested,approved,rejected,processed']]);
        $refund->update(['status' => $data['status'], 'processed_by' => $request->user()->id]);
        $order = $refund->order;

        if ($data['status'] === 'processed') {
            $order->update(['status' => 'refunded']);
            if ($order->orderable instanceof Course && $refund->amount >= $order->total_amount) {
                Enrollment::query()->where('user_id', $order->user_id)->where('course_id', $order->orderable_id)->update(['status' => 'revoked']);
            }
            // NOTE: the actual money return must be executed in the gateway panel; this records the decision.
            app(NotificationService::class)->send($order->user, __('Refund processed'), __('Your refund for order :order was marked as processed.', ['order' => $order->id]), route('orders.show', $order));
        }
        AuditService::log('admin.refund.update', $refund, $data);

        return back()->with('status', __('Saved.'));
    }
}
