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
use Throwable;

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
        $ttl = max(5, (int) site_setting('order_payment_ttl_minutes', config('yazd.public_defaults.order_payment_ttl_minutes', 30)));

        return DB::transaction(function () use ($user, $item, $couponCode, $ttl) {
            // Serialize checkout per user, then lock the item, so repeated clicks and tabs
            // cannot create multiple payable orders for the same entitlement.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $lockedItem = $item->newQuery()->lockForUpdate()->find($item->getKey());
            if (! $lockedItem || ! $this->itemIsAvailable($lockedItem)) {
                throw new PaymentException(__('payment.not_payable'));
            }

            [$subtotal, $description] = $this->priceFor($lockedItem);
            if ($subtotal <= 0) {
                throw new PaymentException(__('payment.not_payable'));
            }
            if ($lockedItem instanceof Course && $user->enrollments()->where('course_id', $lockedItem->id)->where('status', 'active')->exists()) {
                throw new PaymentException(__('payment.already_owned'));
            }

            $existing = Order::query()
                ->where('user_id', $user->id)
                ->where('orderable_type', $lockedItem::class)
                ->where('orderable_id', $lockedItem->getKey())
                ->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();
            if ($existing) {
                throw new PaymentException(__('A payment for this item is already in progress.'));
            }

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
                'orderable_type' => $lockedItem::class,
                'orderable_id' => $lockedItem->getKey(),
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

    private function itemIsAvailable(Model $item): bool
    {
        if ($item instanceof Course) {
            return $item->isPublished();
        }
        if ($item instanceof DiscussionSession) {
            return $item->isOpenForRegistration();
        }
        if ($item instanceof ClassSlot) {
            return (bool) $item->is_published && $item->starts_at && ! $item->starts_at->isPast();
        }

        return false;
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
        $ttl = max(5, (int) site_setting('order_payment_ttl_minutes', config('yazd.public_defaults.order_payment_ttl_minutes', 30)));

        $prepared = DB::transaction(function () use ($order, $ttl) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if (in_array($locked->status, ['paid', 'partially_refunded', 'refunded'], true)) {
                throw new PaymentException(__('payment.already_paid'));
            }
            if ($locked->status !== 'pending') {
                throw new PaymentException(__('This order is not payable.'));
            }
            if ($locked->expires_at && $locked->expires_at->isPast()) {
                $locked->update(['status' => 'expired']);
                Payment::query()->where('order_id', $locked->id)->whereIn('status', ['initializing', 'initiated'])->update(['status' => 'expired']);
                $this->releaseReservations($locked);

                return ['expired' => true, 'order' => $locked->refresh()];
            }

            // Zero-value orders (for example after a 100% coupon) never touch the gateway.
            if ((int) $locked->total_amount <= 0) {
                return ['zero' => true, 'order' => $locked];
            }

            $gateway = $this->gateways->gateway();
            if (! $gateway->isConfigured()) {
                throw new PaymentException(__('payment.not_configured'));
            }

            // Expire stale attempts, then reject a new attempt while another one is active.
            Payment::query()->where('order_id', $locked->id)
                ->whereIn('status', ['initializing', 'initiated'])
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', now())
                ->update(['status' => 'expired']);

            $active = Payment::query()
                ->where('order_id', $locked->id)
                ->whereIn('status', ['initializing', 'initiated', 'verifying'])
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();
            if ($active) {
                throw new PaymentException(__('A payment for this order is already in progress.'));
            }

            $payment = Payment::create([
                'order_id' => $locked->id,
                'gateway' => $gateway->name(),
                'authority' => null,
                'amount' => $locked->total_amount,
                'status' => 'initializing',
                'expires_at' => now()->addMinutes($ttl),
            ]);

            return ['zero' => false, 'order' => $locked, 'payment_id' => $payment->id, 'gateway' => $gateway];
        });

        if (! empty($prepared['expired'])) {
            $this->bookings->promoteWaitlistForOrder($prepared['order']);
            throw new PaymentException(__('This order has expired.'));
        }
        if (! empty($prepared['zero'])) {
            $completed = $this->completeZeroValueOrder($prepared['order']);

            return ['redirect_url' => route('orders.show', $completed), 'authority' => null, 'zero' => true];
        }

        $order = $prepared['order'];
        $gateway = $prepared['gateway'];
        $paymentId = $prepared['payment_id'];

        // Slow external request runs OUTSIDE database transactions and row locks.
        try {
            $init = $gateway->initiate($order);
        } catch (Throwable $e) {
            $this->failInitialization($paymentId, (string) $e->getMessage());
            throw $e instanceof PaymentException ? $e : new PaymentException(__('payment.init_failed'));
        }

        $finished = DB::transaction(function () use ($order, $paymentId, $init, $ttl) {
            $payment = Payment::query()->lockForUpdate()->find($paymentId);
            $locked = Order::query()->lockForUpdate()->find($order->id);
            if (! $payment || ! $locked || $payment->status !== 'initializing' || $locked->status !== 'pending'
                || ($locked->expires_at && $locked->expires_at->isPast())) {
                if ($payment && $payment->status === 'initializing') {
                    $payment->update(['status' => 'cancelled', 'payload' => ['reason' => 'order_not_payable_after_init']]);
                }
                if ($locked && $locked->status === 'pending' && $locked->expires_at && $locked->expires_at->isPast()) {
                    $locked->update(['status' => 'expired']);
                    $this->releaseReservations($locked);
                }

                return null;
            }

            $payment->update([
                'authority' => $init['authority'],
                'status' => 'initiated',
                'expires_at' => now()->addMinutes($ttl),
            ]);
            $locked->update([
                'authority' => $init['authority'],
                'expires_at' => now()->addMinutes($ttl),
            ]);

            return $init;
        });

        if (! $finished) {
            throw new PaymentException(__('payment.init_failed'));
        }

        return $finished;
    }

    private function failInitialization(int $paymentId, string $reason): void
    {
        $order = DB::transaction(function () use ($paymentId, $reason) {
            $payment = Payment::query()->lockForUpdate()->find($paymentId);
            if (! $payment || ! in_array($payment->status, ['initializing', 'initiated'], true)) {
                return null;
            }
            $payment->update(['status' => 'failed', 'payload' => ['init_error' => $reason]]);
            $order = Order::query()->lockForUpdate()->find($payment->order_id);
            if ($order && $order->status === 'pending') {
                $order->update(['status' => 'failed']);
                $this->releaseReservations($order);
            }

            return $order;
        });

        if ($order) {
            $this->bookings->promoteWaitlistForOrder($order);
        }
    }

    /** Mark a zero-total order as paid without creating a fake gateway payment record. */
    public function completeZeroValueOrder(Order $order): Order
    {
        $outcome = DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->status === 'paid') {
                return ['order' => $locked, 'changed' => false];
            }
            if ($locked->status !== 'pending') {
                throw new PaymentException(__('This order is not payable.'));
            }
            if ((int) $locked->total_amount > 0) {
                throw new PaymentException(__('payment.not_payable'));
            }
            if ($locked->expires_at && $locked->expires_at->isPast()) {
                $locked->update(['status' => 'expired']);
                $this->releaseReservations($locked);

                return ['order' => $locked->refresh(), 'changed' => false, 'expired' => true];
            }
            $eligibility = $this->evaluateActivation($locked);
            if (! $eligibility['ok']) {
                throw new PaymentException($eligibility['reason']);
            }

            $locked->update(['status' => 'paid', 'reference' => 'ZERO-'.$locked->id, 'paid_at' => now()]);
            $this->consumeCoupon($locked);
            $this->activate($locked);

            return ['order' => $locked->refresh(), 'changed' => true];
        });

        if (! empty($outcome['expired'])) {
            $this->bookings->promoteWaitlistForOrder($outcome['order']);
            throw new PaymentException(__('This order has expired.'));
        }

        $order = $outcome['order'];
        if (! empty($outcome['changed'])) {
            app(NotificationService::class)->send($order->user, __('notifications.payment_success_title'), __('notifications.payment_success_body', ['order' => $order->id]), route('dashboard'));
        }

        return $order;
    }

    /**
     * Handle a gateway callback safely:
     * 1) claim the attempt in a short transaction;
     * 2) verify with the provider outside row locks;
     * 3) finalize in a transaction after re-checking all entitlements.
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

        $claim = DB::transaction(function () use ($payment, $gatewayName, $authority) {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $order = Order::query()->lockForUpdate()->findOrFail($locked->order_id);

            if ($locked->gateway !== $gatewayName || ! hash_equals((string) $locked->authority, $authority)) {
                throw new PaymentException(__('payment.invalid_callback'));
            }
            if ((int) $locked->amount !== (int) $order->total_amount) {
                throw new PaymentException(__('payment.invalid_callback'));
            }
            if ($locked->status === 'verified' || ($locked->status === 'reconciliation_required' && $locked->verified_at)) {
                return ['done' => true, 'order' => $order, 'payment_id' => $locked->id];
            }
            if ($locked->status === 'verifying' && $locked->updated_at && $locked->updated_at->gt(now()->subMinutes(2))) {
                return ['done' => true, 'order' => $order, 'payment_id' => $locked->id];
            }

            $previous = $locked->status;
            $locked->update(['status' => 'verifying']);

            return ['proceed' => true, 'order' => $order, 'payment_id' => $locked->id, 'previous' => $previous];
        });

        if (! empty($claim['done'])) {
            return $claim['order']->refresh();
        }

        $paymentId = $claim['payment_id'];
        $order = $claim['order'];

        try {
            $result = $gateway->verify($order, $callback, $authority);
        } catch (Throwable $e) {
            DB::transaction(function () use ($paymentId, $claim, $e) {
                $locked = Payment::query()->lockForUpdate()->find($paymentId);
                if ($locked && $locked->status === 'verifying') {
                    $locked->update(['status' => $claim['previous'], 'payload' => ['verify_error' => $e->getMessage()]]);
                }
            });
            throw new PaymentException(__('payment.verify_failed'));
        }

        $outcome = DB::transaction(function () use ($paymentId, $result, $callback) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($paymentId);
            $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);

            if ($payment->status === 'verified' || ($payment->status === 'reconciliation_required' && $payment->verified_at)) {
                return ['order' => $order, 'notify_user' => false, 'promote' => false];
            }

            if (! $result->success) {
                if ($payment->status !== 'verifying') {
                    return ['order' => $order, 'notify_user' => false, 'promote' => false];
                }
                $payment->update(['status' => 'failed', 'payload' => $result->raw ?: ['callback' => $callback]]);

                $otherActive = Payment::query()
                    ->where('order_id', $order->id)
                    ->where('id', '!=', $payment->id)
                    ->whereIn('status', ['initializing', 'initiated', 'verifying'])
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->exists();

                $promote = false;
                if ($order->status === 'pending' && ! $otherActive) {
                    $expired = $order->expires_at && $order->expires_at->isPast();
                    $order->update(['status' => $expired ? 'expired' : 'failed']);
                    $this->releaseReservations($order);
                    $promote = true;
                }

                return ['order' => $order->refresh(), 'notify_user' => false, 'promote' => $promote];
            }

            // Verification may have finished after a concurrent cancel/expire changed the
            // attempt state. A successful gateway result must still be stored as evidence.
            if ($payment->status !== 'verifying') {
                $changedTo = (string) $payment->status;
                $payment->update([
                    'status' => 'reconciliation_required',
                    'reference_id' => $result->reference,
                    'verified_at' => now(),
                    'payload' => ['result' => $result->raw, 'reason' => 'state_changed_during_verification', 'previous_status' => $changedTo],
                ]);
                Log::warning('payment.reconciliation_required', ['order_id' => $order->id, 'payment_id' => $payment->id, 'reason' => 'state_changed_during_verification']);

                return ['order' => $order->refresh(), 'notify_user' => false, 'notify_admin' => true, 'promote' => true, 'reason' => 'state_changed_during_verification'];
            }

            $eligibility = $this->evaluateActivation($order);

            if (! $eligibility['ok']) {
                $expired = $order->status === 'pending' && $order->expires_at && $order->expires_at->isPast();
                if ($order->status === 'pending') {
                    $order->update(['status' => $expired ? 'expired' : 'cancelled']);
                }
                if (in_array($order->status, ['cancelled', 'expired', 'failed'], true)) {
                    $this->releaseReservations($order);
                }
                $payment->update([
                    'status' => 'reconciliation_required',
                    'reference_id' => $result->reference,
                    'verified_at' => now(),
                    'payload' => ['result' => $result->raw, 'reason' => $eligibility['reason'], 'late_callback' => true],
                ]);
                Log::warning('payment.reconciliation_required', ['order_id' => $order->id, 'payment_id' => $payment->id, 'reason' => $eligibility['reason']]);

                return ['order' => $order->refresh(), 'notify_user' => false, 'notify_admin' => true, 'promote' => true, 'reason' => $eligibility['reason']];
            }

            try {
                DB::transaction(function () use ($payment, $order, $result) {
                    $payment->update([
                        'status' => 'verified',
                        'reference_id' => $result->reference,
                        'payload' => $result->raw,
                        'verified_at' => now(),
                    ]);
                    $order->update(['status' => 'paid', 'reference' => $result->reference, 'paid_at' => now()]);
                    $this->consumeCoupon($order);
                    $this->activate($order);
                });

                return ['order' => $order->refresh(), 'notify_user' => true, 'promote' => false];
            } catch (Throwable $e) {
                // Nested transaction rolled back entitlement changes. Keep the money evidence.
                $order->refresh();
                $payment->update([
                    'status' => 'reconciliation_required',
                    'reference_id' => $result->reference,
                    'verified_at' => now(),
                    'payload' => ['result' => $result->raw, 'reason' => 'activation_failed', 'error' => $e->getMessage()],
                ]);
                if ($order->status === 'pending') {
                    $order->update(['status' => 'cancelled']);
                    $this->releaseReservations($order);
                }
                Log::error('payment.activation_failed_after_verify', ['order_id' => $order->id, 'payment_id' => $payment->id, 'error' => $e->getMessage()]);

                return ['order' => $order->refresh(), 'notify_user' => false, 'notify_admin' => true, 'promote' => true, 'reason' => 'activation_failed'];
            }
        });

        $order = $outcome['order'];
        if (! empty($outcome['promote'])) {
            $this->bookings->promoteWaitlistForOrder($order);
        }
        if (! empty($outcome['notify_user'])) {
            app(NotificationService::class)->send($order->user, __('notifications.payment_success_title'), __('notifications.payment_success_body', ['order' => $order->id]), route('dashboard'));
        }
        if (! empty($outcome['notify_admin'])) {
            $this->notifyAdmins(
                __('Payment needs review'),
                __('A verified payment for order :order needs manual review (:reason). Do not deliver the item until it is checked.', ['order' => $order->id, 'reason' => $outcome['reason'] ?? '']),
                route('admin.orders.show', $order),
            );
        }

        return $order;
    }

    /** Cancel an unpaid order and invalidate every open payment attempt. Idempotent. */
    public function cancelOrder(Order $order, string $reason = 'cancelled'): Order
    {
        $result = DB::transaction(function () use ($order, $reason) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (in_array($locked->status, ['paid', 'partially_refunded', 'refunded'], true)) {
                throw new PaymentException(__('Paid orders cannot be cancelled.'));
            }
            if ($locked->status === 'cancelled') {
                return ['order' => $locked, 'changed' => false];
            }
            $locked->update(['status' => 'cancelled']);
            // Do not cancel a payment that is currently being verified with the gateway.
            // Its callback must be able to store the gateway result (or reconciliation).
            Payment::query()->where('order_id', $locked->id)
                ->whereIn('status', ['initializing', 'initiated'])
                ->update(['status' => 'cancelled']);
            $this->releaseReservations($locked);

            return ['order' => $locked->refresh(), 'changed' => true, 'reason' => $reason];
        });

        if (! empty($result['changed'])) {
            Log::info('order.cancelled', ['order_id' => $result['order']->id, 'reason' => $reason]);
            $this->bookings->promoteWaitlistForOrder($result['order']);
        }

        return $result['order'];
    }

    /** Evaluate whether the order can still grant its entitlement. Locks the item and hold rows. */
    private function evaluateActivation(Order $order): array
    {
        if ($order->status !== 'pending') {
            return ['ok' => false, 'reason' => 'order_'.$order->status];
        }
        if ($order->expires_at && $order->expires_at->isPast()) {
            return ['ok' => false, 'reason' => 'order_expired'];
        }

        $item = $order->orderable()->lockForUpdate()->first();
        if (! $item) {
            return ['ok' => false, 'reason' => 'item_missing'];
        }

        if ($item instanceof Course) {
            return $item->isPublished()
                ? ['ok' => true, 'reason' => '']
                : ['ok' => false, 'reason' => 'course_unavailable'];
        }

        if ($item instanceof DiscussionSession) {
            if (! $item->isOpenForRegistration()) {
                return ['ok' => false, 'reason' => 'session_unavailable'];
            }
            $registration = DiscussionRegistration::query()
                ->where('discussion_session_id', $item->id)
                ->where('user_id', $order->user_id)
                ->where('order_id', $order->id)
                ->where('status', 'pending_payment')
                ->lockForUpdate()
                ->first();
            if (! $registration) {
                return ['ok' => false, 'reason' => 'registration_not_eligible'];
            }
            if ($item->occupiedCount() > (int) $item->capacity) {
                return ['ok' => false, 'reason' => 'capacity_exceeded'];
            }

            return ['ok' => true, 'reason' => ''];
        }

        if ($item instanceof ClassSlot) {
            if (! $item->is_published || ! $item->starts_at || $item->starts_at->isPast()) {
                return ['ok' => false, 'reason' => 'class_unavailable'];
            }
            $booking = ClassBooking::query()
                ->where('class_slot_id', $item->id)
                ->where('user_id', $order->user_id)
                ->where('order_id', $order->id)
                ->where('status', 'pending_payment')
                ->lockForUpdate()
                ->first();
            if (! $booking) {
                return ['ok' => false, 'reason' => 'booking_not_eligible'];
            }
            if ($item->occupiedCount() > (int) $item->capacity) {
                return ['ok' => false, 'reason' => 'capacity_exceeded'];
            }

            return ['ok' => true, 'reason' => ''];
        }

        return ['ok' => false, 'reason' => 'unknown_item'];
    }

    /** Grant the paid entitlement after server-side verification. Never creates a cancelled hold. */
    public function activate(Order $order): void
    {
        $item = $order->orderable()->lockForUpdate()->first();
        $user = $order->user;
        if (! $item || ! $user) {
            throw new PaymentException(__('The order item is not available.'));
        }

        if ($item instanceof Course) {
            if (! $item->isPublished()) {
                throw new PaymentException(__('The course is not available.'));
            }
            $this->enrollments->enroll($user, $item, 'purchase');
            $this->completeReferral($user);
        } elseif ($item instanceof DiscussionSession) {
            $registration = DiscussionRegistration::query()
                ->where('discussion_session_id', $item->id)->where('user_id', $user->id)
                ->where('order_id', $order->id)->where('status', 'pending_payment')->lockForUpdate()->first();
            if (! $registration) {
                throw new PaymentException(__('The booking is not eligible for confirmation.'));
            }
            if (! $item->isOpenForRegistration() || $item->occupiedCount() > (int) $item->capacity) {
                throw new PaymentException(__('The booking is not eligible for confirmation.'));
            }
            $registration->update(['status' => 'confirmed', 'payment_status' => 'paid']);
            AuditService::log('booking.confirm', $registration, ['order_id' => $order->id, 'user_id' => $user->id]);
            $this->completeReferral($user);
        } elseif ($item instanceof ClassSlot) {
            $booking = ClassBooking::query()
                ->where('class_slot_id', $item->id)->where('user_id', $user->id)
                ->where('order_id', $order->id)->where('status', 'pending_payment')->lockForUpdate()->first();
            if (! $booking) {
                throw new PaymentException(__('The booking is not eligible for confirmation.'));
            }
            if (! $item->is_published || $item->starts_at->isPast() || $item->occupiedCount() > (int) $item->capacity) {
                throw new PaymentException(__('The booking is not eligible for confirmation.'));
            }
            $booking->update(['status' => 'confirmed', 'payment_status' => 'paid']);
            AuditService::log('booking.confirm', $booking, ['order_id' => $order->id, 'user_id' => $user->id]);
            $this->completeReferral($user);
        } else {
            throw new PaymentException(__('payment.not_payable'));
        }
    }

    /** Move coupon capacity from reservation to final usage after successful payment. */
    public function consumeCoupon(Order $order): void
    {
        $reservation = CouponReservation::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($reservation && ! $reservation->consumed_at && ! $reservation->released_at) {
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
                Payment::query()->where('order_id', $locked->id)->whereIn('status', ['initializing', 'initiated'])->update(['status' => 'expired']);
                $this->releaseReservations($locked);
                $this->bookings->promoteWaitlistForOrder($locked);

                return true;
            });
            if ($changed) {
                $count++;
                Log::info('order.expired', ['order_id' => $order->id]);
            }
        }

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

            $refund = Refund::create([
                'order_id' => $locked->id,
                'requested_by' => $requester?->id ?? $locked->user_id,
                'processed_by' => $processor?->id,
                'amount' => $amount,
                'reason' => $reason,
                'status' => 'requested',
            ]);
            AuditService::log('refund.request', $refund, ['order_id' => $locked->id, 'amount' => $amount]);

            return $refund;
        });
    }

    /**
     * Update a refund state with a strict state machine. Money is returned manually in the
     * gateway panel; only "processed" updates the order/enrollment and notifies the user.
     */
    public function updateRefund(Refund $refund, string $status, ?User $processor = null): Refund
    {
        if (! in_array($status, Refund::STATUSES, true)) {
            throw new PaymentException(__('Invalid refund status.'));
        }

        $result = DB::transaction(function () use ($refund, $status, $processor) {
            $refund = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            $order = Order::query()->lockForUpdate()->findOrFail($refund->order_id);

            if ($refund->status === $status) {
                return ['refund' => $refund, 'order' => $order, 'notify' => false, 'changed' => false];
            }
            $allowed = [
                'requested' => ['approved', 'rejected', 'processing', 'processed'],
                'approved' => ['processing', 'rejected', 'processed'],
                'processing' => ['processed', 'failed'],
                'failed' => ['processing', 'rejected'],
                'processed' => [],
                'rejected' => [],
            ];
            if (! in_array($status, $allowed[$refund->status] ?? [], true)) {
                throw new PaymentException(__('Invalid refund status transition.'));
            }

            if ($status === 'processed') {
                $otherProcessed = (int) Refund::query()->where('order_id', $order->id)->where('status', 'processed')->where('id', '!=', $refund->id)->sum('amount');
                if ($otherProcessed + (int) $refund->amount > (int) $order->total_amount) {
                    throw new PaymentException(__('Refund total exceeds the paid amount.'));
                }
            }

            $fromStatus = $refund->status;
            $data = ['status' => $status, 'processed_by' => $processor?->id ?? $refund->processed_by];
            if ($status === 'processed') {
                $data['processed_at'] = $refund->processed_at ?? now();
            }
            $refund->update($data);
            AuditService::log('refund.status', $refund, ['order_id' => $order->id, 'from' => $fromStatus, 'to' => $status]);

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
                    if ($order->orderable instanceof ClassSlot || $order->orderable instanceof DiscussionSession) {
                        app(BookingService::class)->promoteWaitlist($order->orderable);
                    }
                }

                return ['refund' => $refund->refresh(), 'order' => $order->refresh(), 'notify' => true, 'changed' => true];
            }

            return ['refund' => $refund->refresh(), 'order' => $order, 'notify' => false, 'changed' => true];
        });

        if (! empty($result['changed']) && $result['refund']->status === 'processed') {
            $order = $result['order'];
            app(NotificationService::class)->send(
                $order->user,
                __('Refund processed'),
                __('Your refund for order :order was marked as processed. The money is returned through the payment gateway panel.', ['order' => $order->id]),
                route('orders.show', $order),
            );
        }

        return $result['refund'];
    }

    protected function completeReferral(User $user): void
    {
        Referral::query()->where('referred_id', $user->id)->where('status', 'pending')->update([
            'status' => 'completed',
            'completed_at' => now(),
            'reward_note' => site_setting('referral_reward_note'),
        ]);
    }

    private function notifyAdmins(string $title, string $body, ?string $url = null): void
    {
        $admins = User::query()->where('role', 'admin')->where('is_active', true)->get();
        foreach ($admins as $admin) {
            app(NotificationService::class)->send($admin, $title, $body, $url);
        }
    }
}
