<?php

namespace App\Http\Controllers\Student;

use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Services\EnrollmentService;
use App\Services\NotificationService;
use App\Services\PaymentService;
use Illuminate\Http\Request;

class EnrollmentController extends Controller
{
    public function __construct(
        private EnrollmentService $enrollments,
        private PaymentService $payments,
        private NotificationService $notifications,
    ) {}

    public function store(Request $request, Course $course)
    {
        abort_unless($course->isPublished(), 404);
        $user = $request->user();
        if ($this->enrollments->hasAccess($user, $course)) {
            return redirect()->route('learn.course', $course->slug);
        }

        $data = $request->validate(['coupon' => ['nullable', 'string', 'max:50']]);

        if ($course->isFree()) {
            $this->enrollments->enroll($user, $course, 'free');
            $this->notifications->send($user, __('notifications.enrolled_title'), __('notifications.enrolled_body', ['course' => $course->title]), route('learn.course', $course->slug));

            return redirect()->route('learn.course', $course->slug)->with('status', __('Enrolled'));
        }

        try {
            $order = $this->payments->createOrder($user, $course, $data['coupon'] ?? null);

            if ($order->total_amount === 0) {
                $order->update(['status' => 'paid', 'paid_at' => now(), 'reference' => 'COUPON-'.$order->id]);
                $this->payments->activate($order);

                return redirect()->route('learn.course', $course->slug)->with('status', __('payment.paid'));
            }

            $init = $this->payments->startPayment($order);

            return redirect()->away($init['redirect_url']);
        } catch (PaymentException $e) {
            return back()->withErrors(['coupon' => $e->getMessage()]);
        }
    }
}
