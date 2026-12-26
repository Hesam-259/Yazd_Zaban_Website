<?php

namespace App\Services;

use App\Exceptions\BookingException;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BookingService
{
    public function bookDiscussion(User $user, DiscussionSession $session): DiscussionRegistration
    {
        return DB::transaction(function () use ($user, $session) {
            // Lock the session row to prevent overselling the last seat.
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

            $taken = $locked->registrations()->whereIn('status', ['confirmed', 'pending_payment'])->count();
            if ($taken >= $locked->capacity) {
                if (! filter_var(site_setting('booking_waitlist_enabled', '1'), FILTER_VALIDATE_BOOL)) {
                    throw new BookingException(__('booking.full'));
                }
                $waitlisted = DiscussionRegistration::query()->updateOrCreate(
                    ['discussion_session_id' => $locked->id, 'user_id' => $user->id],
                    ['status' => 'waitlisted', 'payment_status' => 'not_required', 'booked_at' => now(), 'cancelled_at' => null],
                );

                return $waitlisted;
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

    /** Cancel a booking according to the session cancellation policy. */
    public function cancelDiscussion(DiscussionRegistration $registration): DiscussionRegistration
    {
        return DB::transaction(function () use ($registration) {
            $session = DiscussionSession::query()->lockForUpdate()->findOrFail($registration->discussion_session_id);
            $hours = (int) (site_setting('booking_cancellation_hours', $session->cancellation_hours) ?: $session->cancellation_hours);
            if (now()->gt($session->starts_at->copy()->subHours($hours))) {
                throw new BookingException(__('booking.cancel_too_late', ['hours' => $hours]));
            }
            if ($registration->status === 'cancelled') {
                return $registration;
            }

            $registration->update(['status' => 'cancelled', 'cancelled_at' => now()]);

            if ($registration->payment_status === 'paid') {
                // Refunds need administrator approval before processing.
                Refund::firstOrCreate(
                    ['order_id' => Order::query()->where('user_id', $registration->user_id)->where('orderable_type', DiscussionSession::class)->where('orderable_id', $session->id)->where('status', 'paid')->latest('id')->value('id'), 'amount' => $session->finalPrice()],
                    ['requested_by' => $registration->user_id, 'reason' => 'Cancelled discussion booking', 'status' => 'requested'],
                );
            }

            $this->promoteWaitlist($session);

            return $registration->refresh();
        });
    }

    public function promoteWaitlist(DiscussionSession $session): void
    {
        $taken = $session->registrations()->whereIn('status', ['confirmed', 'pending_payment'])->count();
        if ($taken >= $session->capacity) {
            return;
        }
        $next = $session->registrations()->where('status', 'waitlisted')->oldest('booked_at')->first();
        if ($next) {
            $next->update(['status' => $session->isFree() ? 'confirmed' : 'pending_payment', 'payment_status' => $session->isFree() ? 'not_required' : 'pending']);
        }
    }

    public function bookClass(User $user, ClassSlot $slot): ClassBooking
    {
        return DB::transaction(function () use ($user, $slot) {
            $locked = ClassSlot::query()->lockForUpdate()->findOrFail($slot->id);

            if (! $locked->is_published || $locked->starts_at->isPast()) {
                throw new BookingException(__('booking.not_open'));
            }

            $existing = ClassBooking::query()->where('class_slot_id', $locked->id)->where('user_id', $user->id)->first();
            if ($existing && in_array($existing->status, ['confirmed', 'pending_payment'], true)) {
                throw new BookingException(__('booking.already_booked'));
            }

            // Prevent the learner from holding overlapping confirmed bookings.
            $overlap = ClassBooking::query()
                ->where('user_id', $user->id)
                ->whereIn('status', ['confirmed', 'pending_payment'])
                ->whereHas('slot', function ($q) use ($locked) {
                    $q->where('starts_at', '<', $locked->ends_at)->where('ends_at', '>', $locked->starts_at);
                })
                ->exists();
            if ($overlap) {
                throw new BookingException(__('booking.overlap'));
            }

            $taken = $locked->bookings()->whereIn('status', ['confirmed', 'pending_payment'])->count();
            if ($taken >= $locked->capacity) {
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

    public function cancelClass(ClassBooking $booking): ClassBooking
    {
        $hours = (int) site_setting('booking_cancellation_hours', '24');
        $slot = $booking->slot;
        if (now()->gt($slot->starts_at->copy()->subHours($hours))) {
            throw new BookingException(__('booking.cancel_too_late', ['hours' => $hours]));
        }
        if ($booking->status !== 'cancelled') {
            $booking->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        }

        return $booking->refresh();
    }

    public function confirmAfterPayment(DiscussionRegistration|ClassBooking $booking): void
    {
        $booking->update([
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
    }
}
