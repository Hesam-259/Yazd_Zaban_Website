<?php

namespace App\Http\Controllers\Student;

use App\Exceptions\BookingException;
use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Services\BookingService;
use App\Services\NotificationService;
use App\Services\PaymentService;
use Illuminate\Http\Request;

class BookingController extends Controller
{
    public function __construct(
        private BookingService $bookings,
        private PaymentService $payments,
        private NotificationService $notifications,
    ) {}

    public function index(Request $request)
    {
        return view('student.bookings', [
            'registrations' => DiscussionRegistration::query()->where('user_id', $request->user()->id)->with('session.teacher')->latest('booked_at')->paginate(15, ['*'], 'discussions_page')->withQueryString(),
            'classBookings' => ClassBooking::query()->where('user_id', $request->user()->id)->with('slot.teacher')->latest('booked_at')->paginate(15, ['*'], 'classes_page')->withQueryString(),
        ]);
    }

    public function bookDiscussion(Request $request, DiscussionSession $session)
    {
        abort_unless(feature_enabled('discussion'), 404);
        abort_unless($session->is_published, 404);
        $data = $request->validate(['coupon' => ['nullable', 'string', 'max:50']]);
        $user = $request->user();

        try {
            $registration = $this->bookings->bookDiscussion($user, $session);
        } catch (BookingException $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }

        if ($registration->status === 'waitlisted') {
            return back()->with('status', __('booking.waitlisted'));
        }

        if ($registration->payment_status === 'pending') {
            $order = null;
            try {
                $order = $this->payments->createOrder($user, $session, $data['coupon'] ?? null);
                $init = $this->payments->startPayment($order);

                return redirect()->away($init['redirect_url']);
            } catch (PaymentException $e) {
                if ($order) {
                    try {
                        $this->payments->cancelOrder($order, 'payment_initialization_failed');
                    } catch (PaymentException) {
                    }
                } else {
                    $registration->update(['status' => 'cancelled', 'cancelled_at' => now()]);
                }

                return back()->withErrors(['booking' => $e->getMessage()]);
            }
        }

        $this->notifications->send($user, __('notifications.discussion_booked_title'), __('notifications.discussion_booked_body', ['session' => $session->title]), route('bookings.index'));

        return redirect()->route('bookings.index')->with('status', __('booking.booked'));
    }

    public function cancelDiscussion(Request $request, DiscussionRegistration $registration)
    {
        abort_unless(feature_enabled('discussion'), 404);
        abort_unless($registration->user_id === $request->user()->id, 403);
        try {
            $this->bookings->cancelDiscussion($registration);
        } catch (BookingException $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }

        return back()->with('status', __('booking.cancelled'));
    }

    public function bookClass(Request $request, ClassSlot $slot)
    {
        abort_unless(feature_enabled('classes'), 404);
        abort_unless($slot->is_published, 404);
        $data = $request->validate(['coupon' => ['nullable', 'string', 'max:50']]);
        $user = $request->user();

        try {
            $booking = $this->bookings->bookClass($user, $slot);
        } catch (BookingException $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }

        if ($booking->payment_status === 'pending') {
            $order = null;
            try {
                $order = $this->payments->createOrder($user, $slot, $data['coupon'] ?? null);
                $init = $this->payments->startPayment($order);

                return redirect()->away($init['redirect_url']);
            } catch (PaymentException $e) {
                if ($order) {
                    try {
                        $this->payments->cancelOrder($order, 'payment_initialization_failed');
                    } catch (PaymentException) {
                    }
                } else {
                    $booking->update(['status' => 'cancelled', 'cancelled_at' => now()]);
                }

                return back()->withErrors(['booking' => $e->getMessage()]);
            }
        }

        $this->notifications->send($user, __('notifications.class_booked_title'), __('notifications.class_booked_body', ['slot' => $slot->title]), route('bookings.index'));

        return redirect()->route('bookings.index')->with('status', __('booking.booked'));
    }

    public function cancelClass(Request $request, ClassBooking $booking)
    {
        abort_unless(feature_enabled('classes'), 404);
        abort_unless($booking->user_id === $request->user()->id, 403);
        try {
            $this->bookings->cancelClass($booking);
        } catch (BookingException $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }

        return back()->with('status', __('booking.cancelled'));
    }
}
