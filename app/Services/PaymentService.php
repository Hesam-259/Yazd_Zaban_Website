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
use App\Services\Payment\CallbackResult;
use App\Services\Payment\PaymentManager;
use App\Services\Payment\PaymentResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Global lock order used by payment, booking, enrollment and certificate code:
 * user rows -> catalog/schedule item rows -> orders -> payments (ascending id)
 * -> refunds/coupons/reservations -> booking holds -> enrollments/cycles
 * -> progress/attempts/certificates.
 * External gateway calls run outside database transactions and row locks.
 */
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

    /**
     * Lock user -> item -> order rows in the global order. Must be called inside a transaction.
     *
     * @return array{0:Order, 1:?Model}
     */
    private function lockOrderContext(int $orderId): array
    {
        $snapshot = Order::query()->findOrFail($orderId);
        User::query()->whereKey($snapshot->user_id)->lockForUpdate()->first();
        $item = null;
        $type = (string) $snapshot->orderable_type;
        if (in_array($type, [Course::class, DiscussionSession::class, ClassSlot::class], true)) {
            $item = $type::query()->lockForUpdate()->find($snapshot->orderable_id);
        }
        $order = Order::query()->lockForUpdate()->findOrFail($orderId);

        return [$order, $item];
    }

    public function createOrder(User $user, Model $item, ?string $couponCode = null): Order
    {
        $ttl = max(5, (int) site_setting('order_payment_ttl_minutes', config('yazd.public_defaults.order_payment_ttl_minutes', 30)));

        return DB::transaction(function () use ($user, $item, $couponCode, $ttl) {
            // Lock order: user -> item -> coupon.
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
            [$locked] = $this->lockOrderContext($order->id);

            if (in_array($locked->status, ['paid', 'partially_refunded', 'refunded'], true)) {
                throw new PaymentException(__('payment.already_paid'));
            }
            if ($locked->status !== 'pending') {
                throw new PaymentException(__('This order is not payable.'));
            }
            if ($locked->expires_at && $locked->expires_at->isPast()) {
                $locked->update(['status' => 'expired']);
                $this->expireStaleAttempts($locked);
                $this->releaseReservations($locked);

                return ['expired' => true, 'order' => $locked->refresh()];
            }

            if ((int) $locked->total_amount <= 0) {
                return ['zero' => true, 'order' => $locked];
            }

            $gateway = $this->gateways->gateway();
            if (! $gateway->isConfigured()) {
                throw new PaymentException(__('payment.not_configured'));
            }

            $this->expireStaleAttempts($locked);

            // Active and unresolved reconciliation attempts block new charges. An admin
            // must explicitly resolve an unresolved attempt before another payment starts.
            $active = Payment::query()
                ->where('order_id', $locked->id)
                ->whereIn('status', ['initializing', 'initiated', 'verifying', 'reconciliation_required'])
                ->exists();
            if ($active) {
                throw new PaymentException(__('A payment for this order is already in progress or needs review.'));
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
            [$locked] = $this->lockOrderContext($order->id);
            $payment = Payment::query()->lockForUpdate()->find($paymentId);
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

    private function expireStaleAttempts(Order $order): void
    {
        $payments = Payment::query()
            ->where('order_id', $order->id)
            ->whereIn('status', ['initializing', 'initiated'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        foreach ($payments as $payment) {
            $payment->update(['status' => 'expired']);
        }
    }

    private function failInitialization(int $paymentId, string $reason): void
    {
        $order = DB::transaction(function () use ($paymentId, $reason) {
            $snapshot = Payment::query()->find($paymentId);
            if (! $snapshot) {
                return null;
            }
            [$order] = $this->lockOrderContext($snapshot->order_id);
            $payment = Payment::query()->lockForUpdate()->find($paymentId);
            if (! $payment || ! in_array($payment->status, ['initializing', 'initiated'], true)) {
                return null;
            }
            $payment->update(['status' => 'failed', 'payload' => ['init_error' => $reason]]);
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

    public function completeZeroValueOrder(Order $order): Order
    {
        $outcome = DB::transaction(function () use ($order) {
            [$locked] = $this->lockOrderContext($order->id);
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

    public function handleCallback(string $gatewayName, array $callback): CallbackResult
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

        $lease = max(30, (int) config('yazd.payment.verification_lease_seconds', 120));
        $maxAttempts = max(1, (int) config('yazd.payment.verification_max_attempts', 5));
        $callbackStatus = (string) ($callback['Status'] ?? $callback['status'] ?? '');
        $negativeCallback = array_key_exists('Status', $callback) || array_key_exists('status', $callback)
            ? strtoupper($callbackStatus) !== 'OK'
            : false;

        $claim = DB::transaction(function () use ($payment, $gatewayName, $authority, $callback, $lease, $maxAttempts, $negativeCallback) {
            [$order] = $this->lockOrderContext($payment->order_id);
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->gateway !== $gatewayName || ! hash_equals((string) $locked->authority, $authority)) {
                throw new PaymentException(__('payment.invalid_callback'));
            }
            if ((int) $locked->amount !== (int) $order->total_amount) {
                throw new PaymentException(__('payment.invalid_callback'));
            }
            if ($locked->status === 'verified'
                || ($locked->status === 'reconciliation_required' && ($locked->verified_at || ($locked->payload['reason'] ?? null) === 'verification_retries_exhausted'))) {
                return ['done' => true, 'order' => $order, 'payment' => $locked];
            }

            $now = now();
            $token = (int) $locked->verification_lease_token + 1;

            if ($negativeCallback) {
                // A negative browser status is untrusted, but every real provider verification
                // attempt consumes the bounded budget. Exhaustion goes to reconciliation.
                if ((int) $locked->verification_attempts >= $maxAttempts
                    && ($locked->status === 'verifying' || in_array($locked->status, ['initiating', 'initializing', 'initiated', 'failed', 'cancelled', 'expired'], true))) {
                    $payload = ($locked->payload ?? []) + ['reason' => 'verification_retries_exhausted'];
                    $locked->update([
                        'status' => 'reconciliation_required',
                        'payload' => $payload,
                        'verification_lease_expires_at' => null,
                        'verification_next_attempt_at' => null,
                    ]);

                    return ['exhausted' => true, 'order' => $order->refresh(), 'payment' => $locked->refresh()];
                }
                if ($locked->status === 'verifying') {
                    if (($locked->verification_lease_expires_at && $locked->verification_lease_expires_at->isFuture())
                        || ($locked->verification_next_attempt_at && $locked->verification_next_attempt_at->isFuture())) {
                        return ['busy' => true, 'order' => $order, 'payment' => $locked];
                    }
                    $previous = $locked->payload['previous_status'] ?? 'initiated';
                } else {
                    $previous = $locked->status;
                }
                $payload = array_merge($locked->payload ?? [], [
                    'verification_callback' => $callback,
                    'negative_callback' => true,
                    'previous_status' => $previous,
                    'last_negative_callback' => ['callback' => $callback, 'received_at' => $now->toIso8601String()],
                ]);
                $locked->update([
                    'status' => 'verifying',
                    'payload' => $payload,
                    'verification_started_at' => $now,
                    'verification_lease_expires_at' => $now->copy()->addSeconds($lease),
                    'verification_next_attempt_at' => null,
                    'verification_attempts' => (int) $locked->verification_attempts + 1,
                    'verification_lease_token' => $token,
                ]);

                return ['proceed' => true, 'order' => $order, 'payment' => $locked, 'previous' => $previous, 'token' => $token, 'negative' => true];
            }

            if ($locked->status === 'verifying') {
                if (($locked->verification_lease_expires_at && $locked->verification_lease_expires_at->isFuture())
                    || ($locked->verification_next_attempt_at && $locked->verification_next_attempt_at->isFuture())) {
                    return ['busy' => true, 'order' => $order, 'payment' => $locked];
                }
                if ((int) $locked->verification_attempts >= $maxAttempts) {
                    $payload = ($locked->payload ?? []) + ['reason' => 'verification_retries_exhausted'];
                    $locked->update([
                        'status' => 'reconciliation_required',
                        'payload' => $payload,
                        'verification_lease_expires_at' => null,
                        'verification_next_attempt_at' => null,
                    ]);

                    return ['exhausted' => true, 'order' => $order->refresh(), 'payment' => $locked->refresh()];
                }
                $previous = $locked->payload['previous_status'] ?? 'verifying';
                $payload = array_merge($locked->payload ?? [], ['verification_callback' => $callback, 'previous_status' => $previous, 'negative_callback' => false]);
                $locked->update([
                    'payload' => $payload,
                    'verification_attempts' => (int) $locked->verification_attempts + 1,
                    'verification_started_at' => $now,
                    'verification_lease_expires_at' => $now->copy()->addSeconds($lease),
                    'verification_next_attempt_at' => null,
                    'verification_lease_token' => $token,
                ]);

                return ['proceed' => true, 'order' => $order, 'payment' => $locked, 'previous' => $previous, 'token' => $token, 'negative' => false];
            }

            $previous = $locked->status;
            $payload = array_merge($locked->payload ?? [], ['verification_callback' => $callback, 'previous_status' => $previous, 'negative_callback' => false]);
            $locked->update([
                'status' => 'verifying',
                'payload' => $payload,
                'verification_started_at' => $now,
                'verification_lease_expires_at' => $now->copy()->addSeconds($lease),
                'verification_next_attempt_at' => null,
                'verification_attempts' => (int) $locked->verification_attempts + 1,
                'verification_lease_token' => $token,
            ]);

            return ['proceed' => true, 'order' => $order, 'payment' => $locked, 'previous' => $previous, 'token' => $token, 'negative' => false];
        });

        if (! empty($claim['done'])) {
            return new CallbackResult($claim['order']->refresh(), $claim['payment']->refresh(), 'done');
        }
        if (! empty($claim['busy'])) {
            return new CallbackResult($claim['order']->refresh(), $claim['payment']->refresh(), 'verifying');
        }
        if (! empty($claim['exhausted'])) {
            $this->notifyAdmins(
                __('Payment needs review'),
                __('A payment verification for order :order exhausted its retries and needs manual review.', ['order' => $claim['order']->id]),
                route('admin.orders.show', $claim['order']),
            );

            return new CallbackResult($claim['order'], $claim['payment'], 'reconciliation');
        }

        $outcome = $this->verifyAndFinalize($gateway, $gatewayName, $claim['payment'], $claim['order'], $callback, $authority, (int) $claim['token'], (bool) ($claim['negative'] ?? false));
        if (! empty($outcome['promote'])) {
            $order = Order::query()->find($outcome['order']->id);
            if ($order) {
                $this->bookings->promoteWaitlistForOrder($order);
            }
        }
        if (! empty($outcome['notify_user'])) {
            $order = $outcome['order'];
            app(NotificationService::class)->send($order->user, __('notifications.payment_success_title'), __('notifications.payment_success_body', ['order' => $order->id]), route('dashboard'));
        }
        if (! empty($outcome['notify_admin'])) {
            $order = $outcome['order'];
            $this->notifyAdmins(
                __('Payment needs review'),
                __('A verified payment for order :order needs manual review (:reason). Do not deliver the item until it is checked.', ['order' => $order->id, 'reason' => $outcome['reason'] ?? '']),
                route('admin.orders.show', $order),
            );
        }

        return new CallbackResult($outcome['order'], $outcome['payment'], $outcome['state'] ?? 'finalized');
    }

    /**
     * Retry stale or abandoned verifying attempts. Idempotent and bounded.
     *
     * @return int number of attempts processed
     */
    public function recoverStaleVerifications(int $limit = 50): int
    {
        $lease = max(30, (int) config('yazd.payment.verification_lease_seconds', 120));
        $maxAttempts = max(1, (int) config('yazd.payment.verification_max_attempts', 5));
        $candidates = Payment::query()
            ->where('status', 'verifying')
            ->where(function ($q) {
                $q->whereNull('verification_lease_expires_at')->orWhere('verification_lease_expires_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('verification_next_attempt_at')->orWhere('verification_next_attempt_at', '<=', now());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $processed = 0;
        foreach ($candidates as $candidate) {
            $claim = DB::transaction(function () use ($candidate, $lease, $maxAttempts) {
                $snapshot = Payment::query()->find($candidate->id);
                if (! $snapshot) {
                    return null;
                }
                [$order] = $this->lockOrderContext($snapshot->order_id);
                $locked = Payment::query()->lockForUpdate()->findOrFail($candidate->id);
                $now = now();
                if ($locked->status !== 'verifying') {
                    return null;
                }
                if (($locked->verification_lease_expires_at && $locked->verification_lease_expires_at->isFuture())
                    || ($locked->verification_next_attempt_at && $locked->verification_next_attempt_at->isFuture())) {
                    return null;
                }
                if ((int) $locked->verification_attempts >= $maxAttempts) {
                    $payload = ($locked->payload ?? []) + ['reason' => 'verification_retries_exhausted'];
                    $locked->update([
                        'status' => 'reconciliation_required',
                        'payload' => $payload,
                        'verification_lease_expires_at' => null,
                        'verification_next_attempt_at' => null,
                    ]);

                    return ['exhausted' => true, 'order' => $order->refresh(), 'payment' => $locked->refresh()];
                }
                $callback = $locked->payload['verification_callback'] ?? ['Authority' => (string) $locked->authority, 'Status' => 'OK'];
                if (! is_array($callback)) {
                    $callback = ['Authority' => (string) $locked->authority, 'Status' => 'OK'];
                }
                $negative = (bool) ($locked->payload['negative_callback'] ?? false);
                $token = (int) $locked->verification_lease_token + 1;
                $locked->update([
                    'verification_attempts' => (int) $locked->verification_attempts + 1,
                    'verification_started_at' => $now,
                    'verification_lease_expires_at' => $now->copy()->addSeconds($lease),
                    'verification_next_attempt_at' => null,
                    'verification_lease_token' => $token,
                    'payload' => array_merge($locked->payload ?? [], ['verification_callback' => $callback]),
                ]);

                return ['proceed' => true, 'order' => $order, 'payment' => $locked, 'callback' => $callback, 'token' => $token, 'negative' => $negative];
            });

            if (! $claim) {
                continue;
            }
            if (! empty($claim['exhausted'])) {
                $processed++;
                $this->notifyAdmins(
                    __('Payment needs review'),
                    __('A payment verification for order :order exhausted its retries and needs manual review.', ['order' => $claim['order']->id]),
                    route('admin.orders.show', $claim['order']),
                );

                continue;
            }

            try {
                $gateway = $this->gateways->gateway($claim['payment']->gateway);
            } catch (Throwable $e) {
                Log::error('payment.recovery_gateway_error', ['payment_id' => $claim['payment']->id, 'error' => get_class($e)]);
                $this->deferRetry($claim['payment']->id, 'gateway_error', (int) $claim['token']);

                continue;
            }

            $processed++;
            try {
                $outcome = $this->verifyAndFinalize($gateway, $claim['payment']->gateway, $claim['payment'], $claim['order'], $claim['callback'], (string) $claim['payment']->authority, (int) $claim['token'], (bool) ($claim['negative'] ?? false));
            } catch (Throwable $e) {
                Log::warning('payment.recovery_verify_failed', ['payment_id' => $claim['payment']->id, 'error' => get_class($e)]);

                continue;
            }
            if (! empty($outcome['promote'])) {
                $fresh = Order::query()->find($outcome['order']->id);
                if ($fresh) {
                    $this->bookings->promoteWaitlistForOrder($fresh);
                }
            }
            if (! empty($outcome['notify_user'])) {
                app(NotificationService::class)->send($outcome['order']->user, __('notifications.payment_success_title'), __('notifications.payment_success_body', ['order' => $outcome['order']->id]), route('dashboard'));
            }
            if (! empty($outcome['notify_admin'])) {
                $this->notifyAdmins(
                    __('Payment needs review'),
                    __('A verified payment for order :order needs manual review (:reason). Do not deliver the item until it is checked.', ['order' => $outcome['order']->id, 'reason' => $outcome['reason'] ?? '']),
                    route('admin.orders.show', $outcome['order']),
                );
            }
        }

        return $processed;
    }

    private function deferRetry(int $paymentId, string $reason, int $leaseToken): void
    {
        DB::transaction(function () use ($paymentId, $reason, $leaseToken) {
            $snapshot = Payment::query()->find($paymentId);
            if (! $snapshot) {
                return;
            }
            [$order] = $this->lockOrderContext($snapshot->order_id);
            $locked = Payment::query()->lockForUpdate()->find($paymentId);
            if (! $locked || $locked->status !== 'verifying' || (int) $locked->verification_lease_token !== $leaseToken) {
                return;
            }
            $delay = max(5, (int) config('yazd.payment.verification_retry_delay_seconds', 30));
            $payload = array_merge($locked->payload ?? [], ['verify_error' => $reason]);
            $locked->update([
                'payload' => $payload,
                'verification_lease_expires_at' => now(),
                'verification_next_attempt_at' => now()->addSeconds($delay),
            ]);
        });
    }

    /** Verify with the provider outside locks, then finalize inside one ordered transaction. */
    private function verifyAndFinalize($gateway, string $gatewayName, Payment $claimed, Order $claimedOrder, array $callback, string $authority, int $leaseToken, bool $negativeCallback = false, array $audit = [], ?PaymentResult $verifiedResult = null): array
    {
        if ($verifiedResult) {
            $result = $verifiedResult;
        } else {
            try {
                $result = $gateway->verify($claimedOrder, $callback, $authority);
            } catch (Throwable $e) {
                $this->deferRetry($claimed->id, 'gateway_request_failed', $leaseToken);
                throw new PaymentException(__('payment.verify_failed'));
            }
        }

        return DB::transaction(function () use ($claimed, $result, $callback, $leaseToken, $negativeCallback, $audit) {
            [$order] = $this->lockOrderContext($claimed->order_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($claimed->id);

            // A stale worker cannot overwrite the result of a newer verification lease.
            if ((int) $payment->verification_lease_token !== $leaseToken) {
                return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => false, 'notify_admin' => false, 'state' => 'stale'];
            }

            if ($payment->status === 'verified' || ($payment->status === 'reconciliation_required' && $payment->verified_at)) {
                return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => false, 'notify_admin' => false, 'state' => 'done'];
            }

            if (! $result->success) {
                if ($payment->status !== 'verifying') {
                    return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => false, 'notify_admin' => false, 'state' => 'noop'];
                }
                if ($negativeCallback) {
                    $maxAttempts = max(1, (int) config('yazd.payment.verification_max_attempts', 5));
                    $payload = array_merge($payment->payload ?? [], [
                        'negative_check_result' => 'not_verified',
                        'negative_checked_at' => now()->toIso8601String(),
                    ] + $audit);
                    if ((int) $payment->verification_attempts >= $maxAttempts) {
                        $payload['reason'] = 'verification_retries_exhausted';
                        $payment->update([
                            'status' => 'reconciliation_required',
                            'payload' => $payload,
                            'verification_lease_expires_at' => null,
                            'verification_next_attempt_at' => null,
                        ]);
                        Log::warning('payment.reconciliation_required', ['order_id' => $order->id, 'payment_id' => $payment->id, 'reason' => 'verification_retries_exhausted']);

                        return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => false, 'notify_admin' => true, 'reason' => 'verification_retries_exhausted', 'state' => 'reconciliation'];
                    }
                    $previous = (string) ($payment->payload['previous_status'] ?? 'initiated');
                    if (! in_array($previous, ['initializing', 'initiated', 'failed', 'cancelled', 'expired', 'reconciliation_required'], true)) {
                        $previous = 'initiated';
                    }
                    $payment->update([
                        'status' => $previous,
                        'payload' => $payload,
                        'verification_lease_expires_at' => null,
                        'verification_next_attempt_at' => null,
                    ]);

                    return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => false, 'notify_admin' => false, 'state' => 'pending'];
                }
                $payment->update([
                    'status' => 'failed',
                    'payload' => ['result' => $result->raw ?: ['callback' => $callback]] + $audit,
                    'verification_lease_expires_at' => null,
                    'verification_next_attempt_at' => null,
                ]);

                $otherActive = Payment::query()
                    ->where('order_id', $order->id)
                    ->where('id', '!=', $payment->id)
                    ->whereIn('status', ['initializing', 'initiated', 'verifying', 'reconciliation_required'])
                    ->exists();

                $promote = false;
                if ($order->status === 'pending' && ! $otherActive) {
                    $expired = $order->expires_at && $order->expires_at->isPast();
                    $order->update(['status' => $expired ? 'expired' : 'failed']);
                    $this->releaseReservations($order);
                    $promote = true;
                }

                return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => $promote, 'notify_admin' => false, 'state' => 'failed'];
            }

            if ($payment->status !== 'verifying') {
                $previous = (string) $payment->status;
                $payment->update([
                    'status' => 'reconciliation_required',
                    'reference_id' => $result->reference,
                    'verified_at' => now(),
                    'payload' => ['result' => $result->raw, 'callback' => $callback, 'reason' => 'state_changed_during_verification', 'previous_status' => $previous] + $audit,
                    'verification_lease_expires_at' => null,
                    'verification_next_attempt_at' => null,
                ]);
                Log::warning('payment.reconciliation_required', ['order_id' => $order->id, 'payment_id' => $payment->id, 'reason' => 'state_changed_during_verification']);

                return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => true, 'notify_admin' => true, 'reason' => 'state_changed_during_verification', 'state' => 'reconciliation'];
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
                    'payload' => ['result' => $result->raw, 'callback' => $callback, 'reason' => $eligibility['reason'], 'late_callback' => true] + $audit,
                    'verification_lease_expires_at' => null,
                    'verification_next_attempt_at' => null,
                ]);
                Log::warning('payment.reconciliation_required', ['order_id' => $order->id, 'payment_id' => $payment->id, 'reason' => $eligibility['reason']]);

                return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => true, 'notify_admin' => true, 'reason' => $eligibility['reason'], 'state' => 'reconciliation'];
            }

            try {
                DB::transaction(function () use ($payment, $order, $result, $callback, $audit) {
                    $payment->update([
                        'status' => 'verified',
                        'reference_id' => $result->reference,
                        'payload' => ['result' => $result->raw, 'callback' => $callback] + $audit,
                        'verified_at' => now(),
                        'verification_lease_expires_at' => null,
                        'verification_next_attempt_at' => null,
                    ]);
                    $order->update(['status' => 'paid', 'reference' => $result->reference, 'paid_at' => now()]);
                    $this->consumeCoupon($order);
                    $this->activate($order);
                });

                return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => true, 'promote' => false, 'notify_admin' => false, 'state' => 'paid'];
            } catch (Throwable $e) {
                $payment->refresh();
                $order->refresh();
                $payment->update([
                    'status' => 'reconciliation_required',
                    'reference_id' => $result->reference,
                    'verified_at' => now(),
                    'payload' => ['result' => $result->raw, 'callback' => $callback, 'reason' => 'activation_failed', 'error' => get_class($e)] + $audit,
                    'verification_lease_expires_at' => null,
                    'verification_next_attempt_at' => null,
                ]);
                if ($order->status === 'pending') {
                    $order->update(['status' => 'cancelled']);
                    $this->releaseReservations($order);
                }
                Log::error('payment.activation_failed_after_verify', ['order_id' => $order->id, 'payment_id' => $payment->id, 'error' => $e->getMessage()]);

                return ['order' => $order->refresh(), 'payment' => $payment->refresh(), 'notify_user' => false, 'promote' => true, 'notify_admin' => true, 'reason' => 'activation_failed', 'state' => 'reconciliation'];
            }
        });
    }

    /**
     * Explicit administrator resolution for an unresolved reconciliation payment.
     * "verify" always asks the provider API; it never trusts a browser callback.
     * "release" only marks an unverified attempt failed with a recorded reason.
     */
    public function resolveReconciliation(Payment $payment, User $admin, string $decision, string $reason): Payment
    {
        if (! $admin->isAdmin()) {
            throw new PaymentException(__('Only an administrator can resolve a payment reconciliation.'));
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new PaymentException(__('A reason is required.'));
        }
        if (! in_array($decision, ['verify', 'release'], true)) {
            throw new PaymentException(__('Invalid reconciliation decision.'));
        }
        $snapshot = Payment::query()->findOrFail($payment->id);
        if ($snapshot->status !== 'reconciliation_required') {
            throw new PaymentException(__('This payment is not waiting for reconciliation.'));
        }
        $order = Order::query()->findOrFail($snapshot->order_id);
        $audit = [
            'admin_id' => $admin->id,
            'decision' => $decision,
            'reason' => mb_substr($reason, 0, 1000),
            'resolved_at' => now()->toIso8601String(),
        ];

        if ($decision === 'release') {
            if ($snapshot->verified_at) {
                throw new PaymentException(__('A payment confirmed by the gateway cannot be released. Review or refund it instead.'));
            }
            DB::transaction(function () use ($snapshot, $audit) {
                [$order] = $this->lockOrderContext($snapshot->order_id);
                $locked = Payment::query()->lockForUpdate()->findOrFail($snapshot->id);
                if ($locked->status !== 'reconciliation_required') {
                    throw new PaymentException(__('This payment is not waiting for reconciliation.'));
                }
                if ($locked->verified_at) {
                    throw new PaymentException(__('A payment confirmed by the gateway cannot be released.'));
                }
                $locked->update([
                    'status' => 'failed',
                    'payload' => array_merge($locked->payload ?? [], ['reconciliation_resolution' => $audit]),
                    'verification_lease_expires_at' => null,
                    'verification_next_attempt_at' => null,
                ]);
                AuditService::log('payment.reconcile_release', $locked, $audit);
            });

            return $snapshot->refresh();
        }

        $gateway = $this->gateways->gateway($snapshot->gateway);
        $callback = $snapshot->payload['verification_callback'] ?? ['Authority' => (string) $snapshot->authority, 'Status' => 'OK'];
        if (! is_array($callback)) {
            $callback = ['Authority' => (string) $snapshot->authority, 'Status' => 'OK'];
        }
        $callback['Authority'] = (string) $snapshot->authority;
        // Administrator verification is an explicit provider API check; never let a stored
        // browser Status field decide the outcome.
        $callback['Status'] = 'OK';
        try {
            $result = $gateway->verify($order, $callback, (string) $snapshot->authority);
        } catch (Throwable $e) {
            DB::transaction(function () use ($snapshot, $audit) {
                [$order] = $this->lockOrderContext($snapshot->order_id);
                $locked = Payment::query()->lockForUpdate()->findOrFail($snapshot->id);
                if ($locked->status === 'reconciliation_required') {
                    $locked->update(['payload' => array_merge($locked->payload ?? [], ['reconciliation_review' => $audit + ['result' => 'gateway_error']])]);
                }
                AuditService::log('payment.reconcile_review', $locked, $audit + ['result' => 'gateway_error']);
            });
            throw new PaymentException(__('payment.verify_failed'));
        }
        if (! $result->success) {
            DB::transaction(function () use ($snapshot, $audit) {
                [$order] = $this->lockOrderContext($snapshot->order_id);
                $locked = Payment::query()->lockForUpdate()->findOrFail($snapshot->id);
                if ($locked->status === 'reconciliation_required') {
                    $locked->update(['payload' => array_merge($locked->payload ?? [], ['reconciliation_review' => $audit + ['result' => 'not_verified']])]);
                }
                AuditService::log('payment.reconcile_review', $locked, $audit + ['result' => 'not_verified']);
            });
            throw new PaymentException(__('The gateway did not confirm this payment.'));
        }

        $lease = max(30, (int) config('yazd.payment.verification_lease_seconds', 120));
        $token = DB::transaction(function () use ($snapshot, $lease) {
            [$order] = $this->lockOrderContext($snapshot->order_id);
            $locked = Payment::query()->lockForUpdate()->findOrFail($snapshot->id);
            if ($locked->status === 'verified' || ($locked->status === 'reconciliation_required' && $locked->verified_at)) {
                return null;
            }
            if ($locked->status !== 'reconciliation_required') {
                throw new PaymentException(__('This payment is not waiting for reconciliation.'));
            }
            $token = (int) $locked->verification_lease_token + 1;
            $locked->update([
                'status' => 'verifying',
                'verification_started_at' => now(),
                'verification_lease_expires_at' => now()->addSeconds($lease),
                'verification_next_attempt_at' => null,
                'verification_lease_token' => $token,
            ]);

            return $token;
        });
        if (! $token) {
            return $snapshot->refresh();
        }

        $outcome = $this->verifyAndFinalize($gateway, $snapshot->gateway, $snapshot, $order, $callback, (string) $snapshot->authority, (int) $token, false, ['admin_reconciliation' => $audit], $result);
        AuditService::log('payment.reconcile_verify', Payment::query()->findOrFail($snapshot->id), $audit + ['state' => $outcome['state'] ?? 'finalized']);
        if (! empty($outcome['promote'])) {
            $fresh = Order::query()->find($outcome['order']->id);
            if ($fresh) {
                $this->bookings->promoteWaitlistForOrder($fresh);
            }
        }
        if (! empty($outcome['notify_user'])) {
            app(NotificationService::class)->send($outcome['order']->user, __('notifications.payment_success_title'), __('notifications.payment_success_body', ['order' => $outcome['order']->id]), route('dashboard'));
        }
        if (! empty($outcome['notify_admin'])) {
            $this->notifyAdmins(
                __('Payment needs review'),
                __('A verified payment for order :order needs manual review (:reason). Do not deliver the item until it is checked.', ['order' => $outcome['order']->id, 'reason' => $outcome['reason'] ?? '']),
                route('admin.orders.show', $outcome['order']),
            );
        }

        return Payment::query()->findOrFail($snapshot->id);
    }

    public function cancelOrder(Order $order, string $reason = 'cancelled'): Order
    {
        $result = DB::transaction(function () use ($order, $reason) {
            [$locked] = $this->lockOrderContext($order->id);
            if (in_array($locked->status, ['paid', 'partially_refunded', 'refunded'], true)) {
                throw new PaymentException(__('Paid orders cannot be cancelled.'));
            }
            if ($locked->status === 'cancelled') {
                return ['order' => $locked, 'changed' => false];
            }
            $locked->update(['status' => 'cancelled']);
            // Never cancel a payment that may be verifying; its callback/recovery stores evidence.
            $payments = Payment::query()
                ->where('order_id', $locked->id)
                ->whereIn('status', ['initializing', 'initiated'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($payments as $payment) {
                $payment->update(['status' => 'cancelled']);
            }
            $this->releaseReservations($locked);

            return ['order' => $locked->refresh(), 'changed' => true, 'reason' => $reason];
        });

        if (! empty($result['changed'])) {
            Log::info('order.cancelled', ['order_id' => $result['order']->id, 'reason' => $reason]);
            $this->bookings->promoteWaitlistForOrder($result['order']);
        }

        return $result['order'];
    }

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
            $this->enrollments->enroll($user, $item, 'purchase', $order->id);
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

    public function releaseReservations(Order $order): void
    {
        CouponReservation::query()->where('order_id', $order->id)->whereNull('consumed_at')->whereNull('released_at')
            ->update(['released_at' => now()]);

        $this->bookings->releaseOrderHold($order);
    }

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
                [$locked] = $this->lockOrderContext($order->id);
                if (! $locked || $locked->status !== 'pending' || ! $locked->expires_at || $locked->expires_at->isFuture()) {
                    return false;
                }
                $locked->update(['status' => 'expired']);
                $this->expireStaleAttempts($locked);
                $this->releaseReservations($locked);

                return true;
            });
            if ($changed) {
                $count++;
                Log::info('order.expired', ['order_id' => $order->id]);
                $fresh = Order::query()->find($order->id);
                if ($fresh) {
                    $this->bookings->promoteWaitlistForOrder($fresh);
                }
            }
        }

        // Recovery handles verifying attempts; only non-verifying unpaid attempts expire here.
        $stale = Payment::query()->whereIn('status', ['initializing', 'initiated'])->whereNotNull('expires_at')->where('expires_at', '<', now())->orderBy('id')->limit(200)->get();
        foreach ($stale as $payment) {
            Payment::query()->whereKey($payment->id)->whereIn('status', ['initializing', 'initiated'])->update(['status' => 'expired']);
        }

        return $count;
    }

    public function requestRefund(Order $order, int $amount, string $reason, ?User $requester = null, ?User $processor = null): Refund
    {
        return DB::transaction(function () use ($order, $amount, $reason, $requester, $processor) {
            [$locked] = $this->lockOrderContext($order->id);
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

    public function updateRefund(Refund $refund, string $status, ?User $processor = null, ?string $reference = null): Refund
    {
        if (! in_array($status, Refund::STATUSES, true)) {
            throw new PaymentException(__('Invalid refund status.'));
        }

        $result = DB::transaction(function () use ($refund, $status, $processor, $reference) {
            $snapshot = Refund::query()->findOrFail($refund->id);
            [$order] = $this->lockOrderContext($snapshot->order_id);
            $refund = Refund::query()->lockForUpdate()->findOrFail($snapshot->id);

            if ($refund->status === $status) {
                return ['refund' => $refund, 'order' => $order, 'notify' => false, 'changed' => false];
            }
            $allowed = [
                'requested' => ['approved', 'rejected'],
                'approved' => ['processing', 'rejected'],
                'processing' => ['processed', 'failed'],
                'failed' => ['processing', 'rejected'],
                'processed' => [],
                'rejected' => [],
            ];
            if (! in_array($status, $allowed[$refund->status] ?? [], true)) {
                throw new PaymentException(__('Invalid refund status transition.'));
            }

            if ($status === 'processed') {
                if (trim((string) $reference) === '') {
                    throw new PaymentException(__('A payment gateway refund reference is required before marking a refund as processed.'));
                }
                $otherProcessed = (int) Refund::query()
                    ->where('order_id', $order->id)
                    ->where('status', 'processed')
                    ->where('id', '!=', $refund->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('amount')
                    ->sum();
                if ($otherProcessed + (int) $refund->amount > (int) $order->total_amount) {
                    throw new PaymentException(__('Refund total exceeds the paid amount.'));
                }
            }

            $fromStatus = $refund->status;
            $data = ['status' => $status, 'processed_by' => $processor?->id ?? $refund->processed_by];
            if ($status === 'processed') {
                $data['processed_at'] = $refund->processed_at ?? now();
                $data['reference'] = mb_substr(trim((string) $reference), 0, 191);
            }
            $refund->update($data);
            AuditService::log('refund.status', $refund, ['order_id' => $order->id, 'from' => $fromStatus, 'to' => $status]);

            if ($status === 'processed') {
                $processedTotal = (int) Refund::query()
                    ->where('order_id', $order->id)
                    ->where('status', 'processed')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('amount')
                    ->sum();
                $full = $processedTotal >= (int) $order->total_amount;
                $order->update(['status' => $full ? 'refunded' : 'partially_refunded']);

                if ($full) {
                    $item = $order->orderable()->lockForUpdate()->first();
                    if ($item instanceof Course) {
                        $this->enrollments->revoke($order->user, $item);
                    } elseif ($item instanceof ClassSlot) {
                        $bookings = ClassBooking::query()->where('class_slot_id', $item->id)->where('user_id', $order->user_id)->lockForUpdate()->get();
                        foreach ($bookings as $booking) {
                            $booking->update(['status' => 'cancelled', 'cancelled_at' => now()]);
                        }
                    } elseif ($item instanceof DiscussionSession) {
                        $regs = DiscussionRegistration::query()->where('discussion_session_id', $item->id)->where('user_id', $order->user_id)->lockForUpdate()->get();
                        foreach ($regs as $reg) {
                            $reg->update(['status' => 'cancelled', 'cancelled_at' => now()]);
                        }
                    }
                    if ($item instanceof ClassSlot || $item instanceof DiscussionSession) {
                        app(BookingService::class)->promoteWaitlist($item);
                    }
                }

                return ['refund' => $refund->refresh(), 'order' => $order->refresh(), 'notify' => true, 'changed' => true];
            }

            return ['refund' => $refund->refresh(), 'order' => $order->refresh(), 'notify' => false, 'changed' => true];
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
