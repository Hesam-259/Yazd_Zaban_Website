<?php

namespace App\Services;

use App\Exceptions\BookingException;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\CouponReservation;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BookingService
{
    public function __construct(private SchedulingService $scheduling) {}

    public function bookDiscussion(User $user, DiscussionSession $session): DiscussionRegistration
    {
        return DB::transaction(function () use ($user, $session) {
            // Lock the learner first (stable order), then the session.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $locked = DiscussionSession::query()->lockForUpdate()->findOrFail($session->id);

            if (! $locked->isOpenForRegistration()) {
                throw new BookingException(__('booking.not_open'));
            }

            $existing = DiscussionRegistration::query()
                ->where('discussion_session_id', $locked->id)
                ->where('user_id', $user->id)
                ->first();

            if ($existing && in_array($existing->status, ['confirmed', 'pending_payment', 'waitlisted'], true)) {
                throw new BookingException(__('booking.already_booked'));
            }

            try {
                $this->scheduling->assertNoLearnerOverlap($user, $locked->starts_at, $locked->ends_at, false);
            } catch (RuntimeException) {
                throw new BookingException(__('booking.overlap'));
            }

            if ($locked->seatsLeft() <= 0) {
                if (! filter_var(site_setting('booking_waitlist_enabled', '1'), FILTER_VALIDATE_BOOL)) {
                    throw new BookingException(__('booking.full'));
                }

                return DiscussionRegistration::query()->updateOrCreate(
                    ['discussion_session_id' => $locked->id, 'user_id' => $user->id],
                    ['status' => 'waitlisted', 'payment_status' => 'not_required', 'booked_at' => now(), 'cancelled_at' => null],
                );
            }

            $isPaid = ! $locked->isFree();
            $registration = DiscussionRegistration::query()->updateOrCreate(
                ['discussion_session_id' => $locked->id, 'user_id' => $user->id],
                [
                    'status' => $isPaid ? 'pending_payment' : 'confirmed',
                    'payment_status' => $isPaid ? 'pending' : 'not_required',
                    'booked_at' => now(),
                    'cancelled_at' => null,
                ],
            );

            return $registration;
        });
    }

    /** Cancel a booking according to the session cancellation policy. Paid bookings create a refund request. */
    public function cancelDiscussion(DiscussionRegistration $registration): DiscussionRegistration
    {
        $result = DB::transaction(function () use ($registration) {
            // Global lock order: user -> session -> registration.
            User::query()->whereKey($registration->user_id)->lockForUpdate()->first();
            $session = DiscussionSession::query()->lockForUpdate()->findOrFail($registration->discussion_session_id);
            $registration = DiscussionRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            $hours = (int) (site_setting('booking_cancellation_hours', $session->cancellation_hours) ?: $session->cancellation_hours);
            if (now()->gt($session->starts_at->copy()->subHours($hours))) {
                throw new BookingException(__('booking.cancel_too_late', ['hours' => $hours]));
            }
            if ($registration->status === 'cancelled') {
                return [$registration, false];
            }

            $registration->update(['status' => 'cancelled', 'cancelled_at' => now()]);

            if ($registration->payment_status === 'paid') {
                $order = $this->paidOrderFor($registration->order_id, $registration->user_id, DiscussionSession::class, $session->id);
                if ($order) {
                    $remaining = $order->refundableAmount();
                    if ($remaining > 0) {
                        Refund::firstOrCreate(
                            ['order_id' => $order->id, 'amount' => min($remaining, $session->finalPrice()), 'status' => 'requested'],
                            ['requested_by' => $registration->user_id, 'reason' => 'Cancelled discussion booking'],
                        );
                    }
                }
            } else {
                $this->invalidatePendingOrder($registration->order_id, $registration->user_id, DiscussionSession::class, $session->id);
                $registration->update(['order_id' => null]);
            }

            // A released seat should be offered to the first person on the waitlist.
            $this->promoteWaitlist($session);

            return [$registration->refresh(), true];
        });

        [$registration, $changed] = $result;
        if ($changed) {
            AuditService::log('booking.discussion.cancel', $registration, ['user_id' => $registration->user_id]);
            app(NotificationService::class)->send(
                $registration->user,
                __('Booking cancelled'),
                $registration->payment_status === 'paid'
                    ? __('Your discussion booking was cancelled. A refund request was created for administrator review.')
                    : __('Your free discussion booking was cancelled.'),
                route('bookings.index'),
            );
        }

        return $registration;
    }

    /**
     * Promote the next waitlisted user when a seat becomes free.
     * For paid sessions a real Order with an expiry is created and the user gets a payment link.
     */
    public function promoteWaitlist(DiscussionSession $session): void
    {
        if ($session->isFree()) {
            $this->promoteWaitlistForOrderless($session);

            return;
        }

        DB::transaction(function () use ($session) {
            $locked = DiscussionSession::query()->lockForUpdate()->findOrFail($session->id);
            if (! $locked->isOpenForRegistration() || $locked->seatsLeft() <= 0) {
                return;
            }
            $next = DiscussionRegistration::query()
                ->where('discussion_session_id', $locked->id)
                ->where('status', 'waitlisted')
                ->oldest('booked_at')
                ->lockForUpdate()
                ->first();
            if (! $next) {
                return;
            }
            $existingOrder = Order::query()
                ->where('user_id', $next->user_id)
                ->where('orderable_type', DiscussionSession::class)
                ->where('orderable_id', $locked->id)
                ->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();
            if ($existingOrder) {
                return;
            }

            $ttl = max(5, (int) site_setting('waitlist_payment_deadline_minutes', config('yazd.public_defaults.waitlist_payment_deadline_minutes', 60)));
            $order = Order::create([
                'user_id' => $next->user_id,
                'orderable_type' => DiscussionSession::class,
                'orderable_id' => $locked->id,
                'description' => 'Free Discussion: '.$locked->title,
                'amount' => $locked->finalPrice(),
                'discount_amount' => 0,
                'total_amount' => $locked->finalPrice(),
                'status' => 'pending',
                'expires_at' => now()->addMinutes($ttl),
            ]);
            $next->update(['status' => 'pending_payment', 'payment_status' => 'pending', 'order_id' => $order->id, 'cancelled_at' => null]);

            DB::afterCommit(function () use ($next, $order, $locked, $ttl) {
                app(NotificationService::class)->send(
                    $next->user,
                    __('A seat is available'),
                    __('A seat in :session is now available. Pay within :minutes minutes to keep it.', ['session' => $locked->title, 'minutes' => $ttl]),
                    route('orders.show', $order),
                );
                AuditService::log('booking.waitlist.promote', $next, ['order_id' => $order->id]);
            });
        });
    }

    private function promoteWaitlistForOrderless(DiscussionSession $session): void
    {
        DB::transaction(function () use ($session) {
            $locked = DiscussionSession::query()->lockForUpdate()->findOrFail($session->id);
            if (! $locked->isOpenForRegistration() || $locked->seatsLeft() <= 0) {
                return;
            }
            $next = DiscussionRegistration::query()
                ->where('discussion_session_id', $locked->id)
                ->where('status', 'waitlisted')
                ->oldest('booked_at')
                ->lockForUpdate()
                ->first();
            if (! $next) {
                return;
            }
            $next->update(['status' => 'confirmed', 'payment_status' => 'not_required', 'cancelled_at' => null]);
            DB::afterCommit(function () use ($next, $locked) {
                app(NotificationService::class)->send(
                    $next->user,
                    __('A seat is available'),
                    __('Your waitlist request for :session is confirmed.', ['session' => $locked->title]),
                    route('bookings.index'),
                );
                AuditService::log('booking.waitlist.promote', $next);
            });
        });
    }

    /** Release the seat hold of a failed, expired or cancelled order and offer the seat to the waitlist. */
    public function releaseOrderHold(Order $order): void
    {
        if ($order->orderable instanceof DiscussionSession) {
            DiscussionRegistration::query()
                ->where('discussion_session_id', $order->orderable_id)
                ->where('user_id', $order->user_id)
                ->whereIn('status', ['pending_payment'])
                ->where(function ($q) use ($order) {
                    $q->where('order_id', $order->id)->orWhereNull('order_id');
                })
                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        }
        if ($order->orderable instanceof ClassSlot) {
            ClassBooking::query()
                ->where('class_slot_id', $order->orderable_id)
                ->where('user_id', $order->user_id)
                ->where('status', 'pending_payment')
                ->where(function ($q) use ($order) {
                    $q->where('order_id', $order->id)->orWhereNull('order_id');
                })
                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        }
    }

    /** Called after an order expires or fails so the freed seat can be offered to the waitlist. */
    public function promoteWaitlistForOrder(Order $order): void
    {
        $item = $order->orderable;
        if ($item instanceof DiscussionSession) {
            $this->promoteWaitlist($item);
        }
    }

    public function bookClass(User $user, ClassSlot $slot): ClassBooking
    {
        return DB::transaction(function () use ($user, $slot) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $locked = ClassSlot::query()->lockForUpdate()->findOrFail($slot->id);

            if (! $locked->is_published || $locked->starts_at->isPast()) {
                throw new BookingException(__('booking.not_open'));
            }

            $existing = ClassBooking::query()->where('class_slot_id', $locked->id)->where('user_id', $user->id)->first();
            if ($existing && in_array($existing->status, ClassSlot::OCCUPYING_STATUSES, true)) {
                throw new BookingException(__('booking.already_booked'));
            }

            try {
                $this->scheduling->assertNoLearnerOverlap($user, $locked->starts_at, $locked->ends_at, false);
            } catch (RuntimeException) {
                throw new BookingException(__('booking.overlap'));
            }

            if ($locked->seatsLeft() <= 0) {
                throw new BookingException(__('booking.full'));
            }

            $isPaid = ! $locked->isFree();

            return ClassBooking::query()->updateOrCreate(
                ['class_slot_id' => $locked->id, 'user_id' => $user->id],
                [
                    'status' => $isPaid ? 'pending_payment' : 'confirmed',
                    'payment_status' => $isPaid ? 'pending' : 'not_required',
                    'booked_at' => now(),
                    'cancelled_at' => null,
                ],
            );
        });
    }

    /** Cancel a class booking. Paid bookings create a refund request for administrator processing. */
    public function cancelClass(ClassBooking $booking): ClassBooking
    {
        $result = DB::transaction(function () use ($booking) {
            // Global lock order: user -> class slot -> booking.
            User::query()->whereKey($booking->user_id)->lockForUpdate()->first();
            $slot = ClassSlot::query()->lockForUpdate()->findOrFail($booking->class_slot_id);
            $booking = ClassBooking::query()->lockForUpdate()->findOrFail($booking->id);
            $hours = (int) site_setting('booking_cancellation_hours', '24');
            if (now()->gt($slot->starts_at->copy()->subHours($hours))) {
                throw new BookingException(__('booking.cancel_too_late', ['hours' => $hours]));
            }
            if ($booking->status === 'cancelled') {
                return [$booking, false];
            }

            $booking->update(['status' => 'cancelled', 'cancelled_at' => now()]);

            if ($booking->payment_status === 'paid') {
                $order = $this->paidOrderFor($booking->order_id, $booking->user_id, ClassSlot::class, $slot->id);
                if ($order) {
                    $remaining = $order->refundableAmount();
                    if ($remaining > 0) {
                        Refund::firstOrCreate(
                            ['order_id' => $order->id, 'amount' => min($remaining, (int) $slot->price), 'status' => 'requested'],
                            ['requested_by' => $booking->user_id, 'reason' => 'Cancelled class booking'],
                        );
                    }
                }
            } else {
                $this->invalidatePendingOrder($booking->order_id, $booking->user_id, ClassSlot::class, $slot->id);
                $booking->update(['order_id' => null]);
            }

            return [$booking->refresh(), true];
        });

        [$booking, $changed] = $result;
        if ($changed) {
            AuditService::log('booking.class.cancel', $booking, ['user_id' => $booking->user_id]);
            app(NotificationService::class)->send(
                $booking->user,
                __('Booking cancelled'),
                $booking->payment_status === 'paid'
                    ? __('Your class booking was cancelled. A refund request was created for administrator review.')
                    : __('Your class booking was cancelled.'),
                route('bookings.index'),
            );
        }

        return $booking;
    }

    /** Confirm a pending hold only when it is still eligible. */
    public function confirmAfterPayment(DiscussionRegistration|ClassBooking $booking): void
    {
        DB::transaction(function () use ($booking) {
            // Lock order: user -> item -> booking.
            $snapshot = $booking->newQuery()->findOrFail($booking->id);
            User::query()->whereKey($snapshot->user_id)->lockForUpdate()->first();
            $item = $snapshot instanceof ClassBooking
                ? ClassSlot::query()->lockForUpdate()->findOrFail($snapshot->class_slot_id)
                : DiscussionSession::query()->lockForUpdate()->findOrFail($snapshot->discussion_session_id);
            $locked = $booking->newQuery()->lockForUpdate()->findOrFail($booking->id);
            if ($locked->status !== 'pending_payment') {
                throw new BookingException(__('The booking is not eligible for confirmation.'));
            }
            $available = $locked instanceof ClassBooking
                ? ($item->is_published && ! $item->starts_at->isPast())
                : $item->isOpenForRegistration();
            if (! $available || $item->occupiedCount() > (int) $item->capacity) {
                throw new BookingException(__('The booking is not eligible for confirmation.'));
            }
            $locked->update(['status' => 'confirmed', 'payment_status' => 'paid']);
            AuditService::log('booking.confirm', $locked, ['user_id' => $locked->user_id]);
        });
    }

    /** Cancel an unpaid linked order, its open payment attempts, and its coupon reservation. */
    private function invalidatePendingOrder(?int $orderId, int $userId, string $type, int $itemId): void
    {
        $order = $orderId
            ? Order::query()->lockForUpdate()->find($orderId)
            : Order::query()->where('user_id', $userId)->where('orderable_type', $type)->where('orderable_id', $itemId)
                ->where('status', 'pending')->lockForUpdate()->latest('id')->first();

        if (! $order || $order->status !== 'pending' || $order->user_id !== $userId) {
            return;
        }
        $order->update(['status' => 'cancelled']);
        Payment::query()->where('order_id', $order->id)->whereIn('status', ['initializing', 'initiated'])->update(['status' => 'cancelled']);
        CouponReservation::query()->where('order_id', $order->id)->whereNull('consumed_at')->whereNull('released_at')->update(['released_at' => now()]);
    }

    private function paidOrderFor(?int $orderId, int $userId, string $type, int $itemId): ?Order
    {
        if ($orderId) {
            $order = Order::query()->find($orderId);
            if ($order && in_array($order->status, ['paid', 'partially_refunded'], true)) {
                return $order;
            }
        }

        return Order::query()
            ->where('user_id', $userId)
            ->where('orderable_type', $type)
            ->where('orderable_id', $itemId)
            ->whereIn('status', ['paid', 'partially_refunded'])
            ->latest('id')
            ->first();
    }
}
