<?php

namespace Tests\Feature;

use App\Exceptions\PaymentException;
use App\Models\Coupon;
use App\Models\Course;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\PaymentManager;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['yazd.payment.gateway' => 'test']);
    }

    public function test_coupon_validation_and_quote(): void
    {
        $service = app(PaymentService::class);
        $quote = $service->quote(1500000, 'DEMO10');
        $this->assertSame(150000, $quote['discount']);
        $this->assertSame(1350000, $quote['total']);

        $expired = Coupon::create(['code' => 'OLD', 'type' => 'fixed', 'value' => 1000, 'expires_at' => now()->subDay(), 'is_active' => true]);
        try {
            $service->validateCoupon('OLD', 100000);
            $this->fail('Expired coupon should fail.');
        } catch (PaymentException) {
        }
        $expired->update(['expires_at' => now()->addDay(), 'max_uses' => 1, 'used_count' => 1]);
        $this->expectException(PaymentException::class);
        $service->validateCoupon('OLD', 100000);
    }

    public function test_test_gateway_success_is_idempotent_and_grants_access_once(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();

        $response = $this->actingAs($student)->post(route('courses.enroll', $course->slug));
        $order = Order::where('user_id', $student->id)->latest('id')->firstOrFail();
        $response->assertRedirect();
        $this->assertSame('pending', $order->status);
        $this->assertStringContainsString('payments/callback/test', $response->headers->get('Location'));
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'gateway' => 'test', 'status' => 'initiated']);

        $callbackUrl = route('payments.callback', ['gateway' => 'test', 'Authority' => $order->authority, 'Status' => 'OK']);
        $this->actingAs($student)->get($callbackUrl)->assertRedirect(route('orders.show', $order));

        $order->refresh();
        $this->assertSame('paid', $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('verified', Payment::where('order_id', $order->id)->first()->status);
        $this->assertDatabaseHas('enrollments', ['user_id' => $student->id, 'course_id' => $course->id, 'status' => 'active']);
        $this->assertSame(1, $student->enrollments()->where('course_id', $course->id)->count());
        $this->assertNotNull($student->notifications()->first());

        // Duplicate callback: stays paid, no second payment or enrollment.
        $this->actingAs($student)->get($callbackUrl)->assertRedirect(route('orders.show', $order));
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
        $this->assertSame(1, $student->enrollments()->where('course_id', $course->id)->count());
    }

    public function test_negative_callback_does_not_poison_order_and_valid_callback_can_still_pay(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'c1-advanced')->firstOrFail();
        $this->actingAs($student)->post(route('courses.enroll', $course->slug));
        $order = Order::where('user_id', $student->id)->latest('id')->firstOrFail();

        $negative = route('payments.callback', ['gateway' => 'test', 'Authority' => $order->authority, 'Status' => 'NOK']);
        $this->actingAs($student)->get($negative)->assertRedirect(route('orders.show', $order));

        // An untrusted non-OK browser status does not fail the order; the actual provider attempt is counted once.
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('initiated', Payment::where('order_id', $order->id)->first()->status);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'status' => 'initiated', 'verification_attempts' => 1]);
        $this->assertDatabaseMissing('enrollments', ['user_id' => $student->id, 'course_id' => $course->id]);

        $valid = route('payments.callback', ['gateway' => 'test', 'Authority' => $order->authority, 'Status' => 'OK']);
        $this->actingAs($student)->get($valid)->assertRedirect(route('orders.show', $order));
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertDatabaseHas('enrollments', ['user_id' => $student->id, 'course_id' => $course->id, 'status' => 'active']);
    }

    public function test_wrong_authority_in_callback_is_rejected(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $this->actingAs($student)->get(route('payments.callback', ['gateway' => 'test', 'Authority' => 'FAKE', 'Status' => 'OK']))
            ->assertRedirect(route('orders.index'))->assertSessionHasErrors('payment');
    }

    public function test_100_percent_coupon_completes_order_without_gateway(): void
    {
        Coupon::create(['code' => 'FREE100', 'type' => 'percent', 'value' => 100, 'is_active' => true]);
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'c2-mastery')->firstOrFail();

        $this->actingAs($student)->post(route('courses.enroll', $course->slug), ['coupon' => 'FREE100'])
            ->assertRedirect(route('learn.course', $course->slug));
        $this->assertDatabaseHas('orders', ['user_id' => $student->id, 'status' => 'paid', 'total_amount' => 0]);
        $this->assertDatabaseHas('enrollments', ['user_id' => $student->id, 'course_id' => $course->id, 'status' => 'active']);
    }

    public function test_test_gateway_is_refused_outside_testing_environment(): void
    {
        $this->app['env'] = 'production';
        $gateway = app(PaymentManager::class);
        $this->expectException(PaymentException::class);
        $gateway->gateway('test');
    }

    public function test_cannot_buy_course_twice(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $this->actingAs($student)->post(route('courses.enroll', $course->slug));
        $order = Order::where('user_id', $student->id)->latest('id')->firstOrFail();
        $this->actingAs($student)->get(route('payments.callback', ['gateway' => 'test', 'Authority' => $order->authority, 'Status' => 'OK']));

        $this->actingAs($student)->post(route('courses.enroll', $course->slug))->assertRedirect(route('learn.course', $course->slug));
        $this->assertSame(1, Order::where('user_id', $student->id)->count());
    }

    public function test_student_cannot_pay_another_users_order(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $other = User::factory()->create();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $order = app(PaymentService::class)->createOrder($other, $course);

        $this->actingAs($student)->post(route('orders.pay', $order))->assertForbidden();
        $this->actingAs($student)->get(route('orders.show', $order))->assertForbidden();
    }

    public function test_order_pages_render_for_owner(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $this->actingAs($student)->get(route('orders.index'))->assertOk();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $order = app(PaymentService::class)->createOrder($student, $course);
        $this->actingAs($student)->get(route('orders.show', $order))->assertOk();
    }
}
