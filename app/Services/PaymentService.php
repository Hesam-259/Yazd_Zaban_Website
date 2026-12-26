<?php

namespace App\Services;

use App\Exceptions\PaymentException;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\Coupon;
use App\Models\Course;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Referral;
use App\Models\User;
use App\Services\Payment\PaymentManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(
        private PaymentManager $gateways,
        private EnrollmentService $enrollments,
        private BookingService $bookings,
    ) {}

    /** @return array{subtotal:int, discount:int, total:int, coupon:?Coupon} */
    public function quote(int $subtotal, ?string $couponCode): array
    {
        $coupon = null;
        $discount = 0;
        if ($couponCode) {
            $coupon = $this->validateCoupon($couponCode, $subtotal);
            $discount = $coupon->type === 'percent'
                ? (int) floor($subtotal * min(100, $coupon->value) / 100)
                : min($subtotal, (int) $coupon->value);
        }

        return ['subtotal' => $subtotal, 'discount' => $discount, 'total' => max(0, $subtotal - $discount), 'coupon' => $coupon];
    }

    public function validateCoupon(string $code, int $amount): Coupon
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
        if ($coupon->max_uses !== null && $coupon->used_count >= $coupon->max_uses) {
            throw new PaymentException(__('payment.coupon_used'));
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
        if ($user->enrollments()->where('course_id', $item instanceof Course ? $item->id : 0)->where('status', 'active')->exists()) {
            throw new PaymentException(__('payment.already_owned'));
        }

        $quote = $this->quote($subtotal, $couponCode);

        return DB::transaction(function () use ($user, $item, $description, $quote) {
            // Reserve one coupon use atomically.
            if ($quote['coupon']) {
                $fresh = Coupon::query()->lockForUpdate()->find($quote['coupon']->id);
                if (! $fresh || ! $fresh->is_active || ($fresh->max_uses !== null && $fresh->used_count >= $fresh->max_uses)) {
                    throw new PaymentException(__('payment.coupon_used'));
                }
                $fresh->increment('used_count');
            }

            return Order::create([
                'user_id' => $user->id,
                'coupon_id' => $quote['coupon']?->id,
                'orderable_type' => $item::class,
                'orderable_id' => $item->getKey(),
                'description' => $description,
                'amount' => $quote['subtotal'],
                'discount_amount' => $quote['discount'],
                'total_amount' => $quote['total'],
                'status' => 'pending',
            ]);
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

    public function startPayment(Order $order): array
    {
        if ($order->status === 'paid') {
            throw new PaymentException(__('payment.already_paid'));
        }
        $gateway = $this->gateways->gateway();
        if (! $gateway->isConfigured()) {
            throw new PaymentException(__('payment.not_configured'));
        }

        $init = $gateway->initiate($order);
        $order->update(['authority' => $init['authority']]);
        Payment::create([
            'order_id' => $order->id,
            'gateway' => $gateway->name(),
            'authority' => $init['authority'],
            'amount' => $order->total_amount,
            'status' => 'initiated',
        ]);

        return $init;
    }

    /**
     * Handle the gateway callback. Idempotent: repeated callbacks for a paid order
     * return the existing result without granting access twice.
     */
    public function handleCallback(string $gatewayName, array $callback): Order
    {
        $gateway = $this->gateways->gateway($gatewayName);

        $order = DB::transaction(function () use ($gatewayName, $gateway, $callback) {
            $authority = (string) ($callback['Authority'] ?? $callback['authority'] ?? '');
            if ($authority === '') {
                throw new PaymentException(__('payment.invalid_callback'));
            }
            $order = Order::query()->where('authority', $authority)->lockForUpdate()->first();
            if (! $order) {
                throw new PaymentException(__('payment.invalid_callback'));
            }
            if ($order->status === 'paid') {
                return $order; // duplicate callback, already completed
            }

            $payment = Payment::query()->where('order_id', $order->id)->where('authority', $authority)->latest('id')->first();
            if (! $payment || $payment->gateway !== $gatewayName) {
                throw new PaymentException(__('payment.invalid_callback'));
            }

            $result = $gateway->verify($order, $callback);
            if (! $result->success) {
                $payment->update(['status' => 'failed', 'payload' => $result->raw]);
                $order->update(['status' => 'failed']);
                $this->releaseReservations($order);

                return $order->refresh();
            }

            $payment->update([
                'status' => 'verified',
                'reference_id' => $result->reference,
                'payload' => $result->raw,
                'verified_at' => now(),
            ]);
            $order->update(['status' => 'paid', 'reference' => $result->reference, 'paid_at' => now()]);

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
            $this->bookings->confirmAfterPayment($registration);
            $this->completeReferral($user);
        } elseif ($item instanceof ClassSlot) {
            $booking = ClassBooking::query()->where('class_slot_id', $item->id)->where('user_id', $user->id)->first();
            if (! $booking) {
                $booking = $this->bookings->bookClass($user, $item);
            }
            $this->bookings->confirmAfterPayment($booking);
            $this->completeReferral($user);
        }
    }

    /** Release seat/enrollment holds when payment fails. */
    protected function releaseReservations(Order $order): void
    {
        if ($order->orderable instanceof DiscussionSession) {
            DiscussionRegistration::query()
                ->where('discussion_session_id', $order->orderable_id)
                ->where('user_id', $order->user_id)
                ->where('payment_status', 'pending')
                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        }
        if ($order->orderable instanceof ClassSlot) {
            ClassBooking::query()
                ->where('class_slot_id', $order->orderable_id)
                ->where('user_id', $order->user_id)
                ->where('payment_status', 'pending')
                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        }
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
