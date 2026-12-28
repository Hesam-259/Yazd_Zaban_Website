<?php

namespace App\Services;

use App\Exceptions\PaymentException;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\Coupon;
use App\Models\CouponReservation;
use App\Models\Course;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Referral;
use App\Models\Refund;
use App\Models\User;
use App\Services\Payment\PaymentManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentService
{
    public function __construct(
        private PaymentManager $gateways,
        private EnrollmentService $enrollments,
        private BookingService $bookings,
    ) {}

    /** @return array{subtotal:int, discount:int, total:int, coupon:?Coupon} */
    public function quote(int $subtotal, ?string $couponCode, ?User $user = null): array
    {
        $coupon = null;
        $discount = 0;
        if ($couponCode) {
            $coupon = $this->validateCoupon($couponCode, $subtotal, $user);
            $discount = $coupon->type === 'percent'
                ? (int) floor($subtotal * min(100, (int) $coupon->value) / 100)
                : min($subtotal, (int) $coupon->value);
        }

        return ['subtotal' => $subtotal, 'discount' => $discount, 'total' => max(0, $subtotal - $discount), 'coupon' => $coupon];
    }

    public function validateCoupon(string $code, int $amount, ?User $user = null): Coupon
    {
        $coupon = Coupon::query()->where('code', strtoupper(trim($code)))->first();
        if (! $coupon || ! $coupon->is_active) {
            throw new PaymentException(__('payment.coupon_invalid'));
        }
        if ($coupon->starts_at && $coupon->starts_at->isFuture()) {
            throw new PaymentException(__('payment.coupon_invalid'));
        }
        if ($coupon->expires_at && $coupon->expires_at->isPast()) {
            throw new PaymentException(__('payment.coupon_invalid'));
        }
        $reserved = CouponReservation::query()->where('coupon_id', $coupon->id)->active()->count();
        if ($coupon->max_uses !== null && ((int) $coupon->used_count + $reserved) >= (int) $coupon->max_uses) {
            throw new PaymentException(__('payment.coupon_used'));
        }
        if ($user) {
            $limit = $coupon->max_uses_per_user ?? 1;
            if ($limit !== null && $limit > 0) {
                $mineUsed = CouponReservation::query()->where('coupon_id', $coupon->id)->where('user_id', $user->id)->whereNotNull('consumed_at')->count();
                $mineActive = CouponReservation::query()->where('coupon_id', $coupon->id)->where('user_id', $user->id)->active()->count();
                if (($mineUsed + $mineActive) >= $limit) {
                    throw new PaymentException(__('payment.coupon_used'));
                }
            }
        }
        if ($amount < (int) $coupon->min_amount) {
            throw new PaymentException(__('payment.coupon_min', ['amount' => number_format((int) $coupon->min_amount)]));
        }

        return $coupon;
    }

    public function createOrder(User $user, Model $item, ?string $couponCode = null): Order
    {
        [$subtotal, $description] = $this->priceFor($item);
        if ($subtotal <= 0) {
            throw new PaymentException(__('payment.not_payable'));
        }
        if ($item instanceof Course && $user->enrollments()->where('course_id', $item->id)->where('status', 'active')->exists()) {
            throw new PaymentException(__('payment.already_owned'));
        }

        $ttl = max(5, (int) site_setting('order_payment_ttl_minutes', config('yazd.public_defaults.order_payment_ttl_minutes', 30)));

        return DB::transaction(function () use ($user, $item, $subtotal, $description, $couponCode, $ttl) {
            // Re-validate and reserve the coupon inside the transaction with a row lock.
            $coupon = null;
            $discount = 0;
            if ($couponCode) {
                $coupon = Coupon::query()->where('code', strtoupper(trim($couponCode)))->lockForUpdate()->first();
                if (! $coupon) {
                    throw new PaymentException(__('payment.coupon_invalid'));
                }
                $coupon = $this->validateCoupon($coupon->code, $subtotal, $user);
                $discount = $coupon->type === 'percent'
                    ? (int) floor($subtotal * min(100, (int) $coupon->value) / 100)
                    : min($subtotal, (int) $coupon->value);
            }

            $order = Order::create([
                'user_id' => $user->id,
                'coupon_id' => $coupon?->id,
                'orderable_type' => $item::class,
                'orderable_id' => $item->getKey(),
                'description' => $description,
                'amount' => $subtotal,
                'discount_amount' => $discount,
                'total_amount' => max(0, $subtotal - $discount),
                'status' => 'pending',
                'expires_at' => now()->addMinutes($ttl),
            ]);

            if ($coupon) {
                CouponReservation::create([
                    'coupon_id' => $coupon->id,
                    'order_id' => $order->id,
                    'user_id' => $user->id,
                    'expires_at' => $order->expires_at,
                ]);
            }

            $this->attachBooking($order);

            return $order;
        });
    }

    /** @return array{0:int,1:string} */
    private function priceFor(Model $item): array
    {
        if ($item instanceof Course) {
            return [$item->finalPrice(), 'Course: '.$item->title];
        }
        if ($item instanceof DiscussionSession) {
            return [$item->finalPrice(), 'Free Discussion: '.$item->title];
        }
        if ($item instanceof ClassSlot) {
            return [(int) $item->price, 'Class: '.$item->title];
        }
        throw new PaymentException(__('payment.not_payable'));
    }

    /** Link the pending booking/registration hold to the order that pays for it. */
    private function attachBooking(Order $order): void
    {
        if ($order->orderable instanceof DiscussionSession) {
            DiscussionRegistration::query()
                ->where('discussion_session_id', $order->orderable_id)
                ->where('user_id', $order->user_id)
                ->whereIn('status', ['pending_payment', 'waitlisted'])
                ->update(['order_id' => $order->id]);
        } elseif ($order->orderable instanceof ClassSlot) {
            ClassBooking::query()
                ->where('class_slot_id', $order->orderable_id)
                ->where('user_id', $order->user_id)
                ->where('status', 'pending_payment')
                ->update(['order_id' => $order->id]);
        }
    }

    public function startPayment(Order $order): array
    {
        if (in_array($order->status, ['paid', 'refunded', 'partially_refunded'], true)) {
            throw new PaymentException(__('payment.already_paid'));
        }

        // Zero-value orders (for example after a 100% coupon) never touch the gateway.
        if ((int) $order->total_amount <= 0) {
            $order = $this->completeZeroValueOrder($order);

            return ['redirect_url' => route('orders.show', $order), 'authority' => null, 'zero' => true];
        }

        $gateway = $this->gateways->gateway();
        if (! $gateway->isConfigured()) {
            throw new PaymentException(__('payment.not_configured'));
        }

        $ttl = max(5, (int) site_setting('order_payment_ttl_minutes', config('yazd.public_defaults.order_payment_ttl_minutes', 30)));
        $init = $gateway->initiate($order);

        DB::transaction(function () use ($order, $gateway, $init, $ttl) {
            Payment::create([
                'order_id' => $order->id,
                'gateway' => $gateway->name(),
                'authority' => $init['authority'],
                'amount' => $order->total_amount,
                'status' => 'initiated',
                'expires_at' => now()->addMinutes($ttl),
            ]);
            $order->update([
                'authority' => $init['authority'],
                'status' => 'pending',
                'expires_at' => $order->expires_at && $order->expires_at->isFuture() ? $order->expires_at : now()->addMinutes($ttl),
            ]);
        });

        return $init;
    }

    /** Mark a zero-total order as paid without creating a fake gateway payment record. */
    public function completeZeroValueOrder(Order $order): Order
    {
        $order = DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->status === 'paid') {
                return $locked;
            }
            if ((int) $locked->total_amount > 0) {
                throw new PaymentException(__('payment.not_payable'));
            }
            $locked->update(['status' => 'paid', 'reference' => 'ZERO-'.$locked->id, 'paid_at' => now()]);
            $this->consumeCoupon($locked);
            $this->activate($locked);

            return $locked->refresh();
        });

        if ($order->wasChanged('status')) {
            app(NotificationService::class)->send($order->user, __('notifications.payment_success_title'), __('notifications.payment_success_body', ['order' => $order->id]), route('dashboard'));
        }

        return $order;
    }

    /**
     * Handle the gateway callback. Idempotent and locked:
     * the authority belongs to a Payment attempt, which leads to its Order.
     */
    public function handleCallback(string $gatewayName, array $callback): Order
    {
        $gateway = $this->gateways->gateway($gatewayName);
        $authority = (string) ($callback['Authority'] ?? $callback['authority'] ?? '');
        if ($authority === '') {
            throw new PaymentException(__('payment.invalid_callback'));
        }

        $payment = Payment::query()->where('gateway', $gatewayName)->where('authority', $authority)->first();
        if (! $payment) {
            throw new PaymentException(__('payment.invalid_callback'));
        }

        $order = DB::transaction(function () use ($gatewayName, $gateway, $callback, $payment, $authority) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);

            // Already verified attempt: idempotent success.
            if ($payment->status === 'verified') {
                return $order;
            }
            // Order already paid by another attempt: never register a second payment or grant access twice.
            if (in_array($order->status, ['paid', 'partially_refunded', 'refunded'], true)) {
                $payment->update(['status' => 'superseded', 'payload' => ['note' => 'Order already paid']]);

                return $order;
            }
            if ($payment->gateway !== $gatewayName || ! hash_equals((string) $payment->authority, $authority)) {
                throw new PaymentException(__('payment.invalid_callback'));
            }

            $result = $gateway->verify($order, $callback, $payment->authority);
            if (! $result->success) {
                $payment->update(['status' => 'failed', 'payload' => $result->raw]);
                // A failed attempt never downgrades an order that another attempt already paid.
                if ($order->status === 'pending') {
                    $order->update(['status' => 'failed']);
                    $this->releaseReservations($order);
                    $this->bookings->promoteWaitlistForOrder($order);
                }

                return $order->refresh();
            }

            $payment->update([
                'status' => 'verified',
                'reference_id' => $result->reference,
                'payload' => $result->raw,
                'verified_at' => now(),
            ]);
            $order->update(['status' => 'paid', 'reference' => $result->reference, 'paid_at' => now()]);
            $this->consumeCoupon($order);
            $this->activate($order);

            return $order->refresh();
        });

        if ($order->status === 'paid' && $order->wasChanged('status')) {
            app(NotificationService::class)->send($order->user, __('notifications.payment_success_title'), __('notifications.payment_success_body', ['order' => $order->id]), route('dashboard'));
        }

        return $order;
    }

    /** Grant the paid entitlement after server-side verification. */
    public function activate(Order $order): void
    {
        $item = $order->orderable;
        $user = $order->user;

        if ($item instanceof Course) {
            $this->enrollments->enroll($user, $item, 'purchase');
            $this->completeReferral($user);
        } elseif ($item instanceof DiscussionSession) {
            $registration = DiscussionRegistration::query()
                ->where('discussion_session_id', $item->id)->where('user_id', $user->id)->first();
            if (! $registration) {
                $registration = $this->bookings->bookDiscussion($user, $item);
            }
            $registration->update(['order_id' => $order->id]);
            $this->bookings->confirmAfterPayment($registration);
            $this->completeReferral($user);
        } elseif ($item instanceof ClassSlot) {
            $booking = ClassBooking::query()->where('class_slot_id', $item->id)->where('user_id', $user->id)->first();
            if (! $booking) {
                $booking = $this->bookings->bookClass($user, $item);
            }
            $booking->update(['order_id' => $order->id]);
            $this->bookings->confirmAfterPayment($booking);
            $this->completeReferral($user);
        }
    }

    /** Move coupon capacity from reservation to final usage after successful payment. */
    public function consumeCoupon(Order $order): void
    {
        $reservation = CouponReservation::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($reservation && ! $reservation->consumed_at) {
            $coupon = Coupon::query()->lockForUpdate()->find($reservation->coupon_id);
            if ($coupon) {
                $coupon->increment('used_count');
            }
            $reservation->update(['consumed_at' => now()]);
        }
    }

    /** Release seat holds and coupon reservations for a failed, expired or cancelled order. */
    public function releaseReservations(Order $order): void
    {
        CouponReservation::query()->where('order_id', $order->id)->whereNull('consumed_at')->whereNull('released_at')
            ->update(['released_at' => now()]);

        $this->bookings->releaseOrderHold($order);
    }

    /** Expire stale pending orders, release their holds and coupon reservations. Idempotent. */
    public function expirePendingOrders(): int
    {
        $count = 0;
        $orders = Order::query()
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->limit(200)
            ->get();

        foreach ($orders as $order) {
            $changed = DB::transaction(function () use ($order) {
                $locked = Order::query()->lockForUpdate()->find($order->id);
                if (! $locked || $locked->status !== 'pending' || ! $locked->expires_at || $locked->expires_at->isFuture()) {
                    return false;
                }
                $locked->update(['status' => 'expired']);
                Payment::query()->where('order_id', $locked->id)->where('status', 'initiated')->update(['status' => 'expired']);
                $this->releaseReservations($locked);
                $this->bookings->promoteWaitlistForOrder($locked);

                return true;
            });
            if ($changed) {
                $count++;
                Log::info('order.expired', ['order_id' => $order->id]);
            }
        }

        // Also expire abandoned payment attempts that belong to orders that are no longer pending.
        Payment::query()->where('status', 'initiated')->whereNotNull('expires_at')->where('expires_at', '<', now())->update(['status' => 'expired']);

        return $count;
    }

    /** Create a refund request. Amount and status are validated by the caller. */
    public function requestRefund(Order $order, int $amount, string $reason, ?User $requester = null, ?User $processor = null): Refund
    {
        return DB::transaction(function () use ($order, $amount, $reason, $requester, $processor) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($locked->status, ['paid', 'partially_refunded'], true)) {
                throw new PaymentException(__('Only paid orders can be refunded.'));
            }
            $remaining = $locked->refundableAmount();
            if ($amount <= 0 || $amount > $remaining) {
                throw new PaymentException(__('Refund amount must be between 1 and :max.', ['max' => number_format($remaining)]));
            }

            return Refund::create([
                'order_id' => $locked->id,
                'requested_by' => $requester?->id ?? $locked->user_id,
                'processed_by' => $processor?->id,
                'amount' => $amount,
                'reason' => $reason,
                'status' => 'requested',
            ]);
        });
    }

    /**
     * Update a refund state. Money is returned manually in the gateway panel; only "processed"
     * updates the order/enrollment and notifies the user. Full processed refunds revoke access.
     */
    public function updateRefund(Refund $refund, string $status, ?User $processor = null): Refund
    {
        if (! in_array($status, Refund::STATUSES, true)) {
            throw new PaymentException(__('Invalid refund status.'));
        }

        $result = DB::transaction(function () use ($refund, $status, $processor) {
            $refund = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            $order = Order::query()->lockForUpdate()->findOrFail($refund->order_id);

            $data = ['status' => $status, 'processed_by' => $processor?->id ?? $refund->processed_by];
            if ($status === 'processed') {
                $data['processed_at'] = $refund->processed_at ?? now();
            }
            $refund->update($data);
            $notify = false;

            if ($status === 'processed') {
                $processedTotal = (int) Refund::query()->where('order_id', $order->id)->where('status', 'processed')->sum('amount');
                $full = $processedTotal >= (int) $order->total_amount;
                $order->update(['status' => $full ? 'refunded' : 'partially_refunded']);

                if ($full) {
                    foreach ($order->orderable ? [$order->orderable] : [] as $item) {
                        if ($item instanceof Course) {
                            $this->enrollments->revoke($order->user, $item);
                        } elseif ($item instanceof ClassSlot) {
                            ClassBooking::query()->where('class_slot_id', $item->id)->where('user_id', $order->user_id)
                                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);
                        } elseif ($item instanceof DiscussionSession) {
                            DiscussionRegistration::query()->where('discussion_session_id', $item->id)->where('user_id', $order->user_id)
                                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);
                        }
                    }
                    // Waitlist can move up when a refunded seat is released.
                    if ($order->orderable instanceof ClassSlot || $order->orderable instanceof DiscussionSession) {
                        app(BookingService::class)->promoteWaitlist($order->orderable);
                    }
                }
                $notify = true;
            } elseif ($status === 'rejected' || $status === 'failed') {
                // Keep the order state unchanged; the refund is simply not processed.
            }

            return [$refund->refresh(), $notify];
        });

        [$refund, $notify] = $result;
        if ($notify) {
            $order = $refund->order;
            app(NotificationService::class)->send(
                $order->user,
                __('Refund processed'),
                __('Your refund for order :order was marked as processed. The money is returned through the payment gateway panel.', ['order' => $order->id]),
                route('orders.show', $order),
            );
        }

        return $refund;
    }

    protected function completeReferral(User $user): void
    {
        Referral::query()->where('referred_id', $user->id)->where('status', 'pending')->update([
            'status' => 'completed',
            'completed_at' => now(),
            'reward_note' => site_setting('referral_reward_note'),
        ]);
    }
}
