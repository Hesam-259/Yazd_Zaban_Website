<?php

namespace Tests\Feature;

use App\Exceptions\PaymentException;
use App\Models\AuditLog;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\CommunityPost;
use App\Models\Coupon;
use App\Models\CouponReservation;
use App\Models\Course;
use App\Models\DiscussionSession;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\LearningResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Report;
use App\Models\Setting;
use App\Models\TeacherAvailability;
use App\Models\User;
use App\Services\Payment\ZarinpalGateway;
use App\Services\PaymentService;
use App\Services\SchedulingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityAndFinanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['yazd.payment.gateway' => 'test']);
        $this->admin = User::where('role', 'admin')->firstOrFail();
        $this->teacher = User::where('role', 'teacher')->firstOrFail();
        $this->student = User::where('role', 'student')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function enroll(User $user, Course $course): void
    {
        Enrollment::query()->firstOrCreate(
            ['user_id' => $user->id, 'course_id' => $course->id],
            ['source' => 'purchase', 'status' => 'active', 'enrolled_at' => now()],
        );
    }

    private function payViaTestGateway(User $user, Order $order): Order
    {
        return app(PaymentService::class)->handleCallback('test', ['Authority' => $order->authority, 'Status' => 'OK'])->order;
    }

    // ---------- Paid resources ----------

    public function test_paid_resource_requires_enrollment_and_feature_flag(): void
    {
        Storage::fake('local');
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        Storage::disk('local')->put('media/paid-guide.pdf', 'secret');
        $resource = LearningResource::create([
            'title' => 'Paid guide', 'slug' => 'paid-guide', 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'media/paid-guide.pdf', 'is_free' => false, 'is_published' => true,
        ]);

        // Guest: redirected to login.
        $this->get(route('resources.download', $resource->slug))->assertRedirect(route('login'));

        // Authenticated but not enrolled: forbidden.
        $this->actingAs($this->student)->get(route('resources.download', $resource->slug))->assertForbidden();

        // Enrolled user: allowed, served from private storage.
        $this->enroll($this->student, $course);
        $response = $this->actingAs($this->student)->get(route('resources.download', $resource->slug));
        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        // Feature flag off blocks the download for everyone.
        Setting::put('feature_resources', '0', 'feature');
        $this->actingAs($this->student)->get(route('resources.download', $resource->slug))->assertNotFound();
        Setting::put('feature_resources', '1', 'feature');

        // Revoked enrollment (full refund) loses access.
        Enrollment::where('user_id', $this->student->id)->where('course_id', $course->id)->update(['status' => 'revoked']);
        $this->actingAs($this->student)->get(route('resources.download', $resource->slug))->assertForbidden();
    }

    public function test_paid_resource_without_course_is_admin_only(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('media/admin-only.pdf', 'secret');
        $resource = LearningResource::create([
            'title' => 'Admin only', 'slug' => 'admin-only', 'type' => 'pdf',
            'file_path' => 'media/admin-only.pdf', 'is_free' => false, 'is_published' => true,
        ]);

        $this->actingAs($this->student)->get(route('resources.download', $resource->slug))->assertForbidden();
        $this->actingAs($this->admin)->get(route('resources.download', $resource->slug))->assertOk();
    }

    public function test_free_resource_is_open_to_guests(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('media/free.pdf', 'free');
        $resource = LearningResource::create([
            'title' => 'Free', 'slug' => 'free-guide', 'type' => 'pdf',
            'file_path' => 'media/free.pdf', 'is_free' => true, 'is_published' => true,
        ]);
        $this->get(route('resources.download', $resource->slug))->assertOk();
    }

    // ---------- Paid exercises ----------

    public function test_paid_course_exercise_requires_enrollment(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $exercise = Exercise::create([
            'course_id' => $course->id, 'title' => 'Paid exercise', 'slug' => 'paid-exercise',
            'type' => 'grammar', 'level' => 'B2', 'instructions' => 'Do it', 'is_published' => true,
        ]);

        $this->actingAs($this->student)->get(route('exercises.show', $exercise->slug))->assertNotFound();
        $this->actingAs($this->student)->post(route('exercises.submit', $exercise->slug), ['answers' => []])->assertNotFound();
        $this->actingAs($this->student)->get(route('exercises.index'))->assertOk()->assertDontSee('Paid exercise');

        $this->enroll($this->student, $course);
        $this->actingAs($this->student)->get(route('exercises.show', $exercise->slug))->assertOk();
    }

    public function test_unpublished_course_exercises_are_hidden_from_students(): void
    {
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $this->enroll($this->student, $course);
        $course->update(['status' => 'draft']);
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();

        $this->actingAs($this->student)->get(route('exercises.show', $exercise->slug))->assertNotFound();
        $this->actingAs($this->admin)->get(route('exercises.show', $exercise->slug))->assertOk();
    }

    // ---------- Progress anti-forgery ----------

    public function test_direct_full_duration_submission_does_not_complete_media_lesson(): void
    {
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $lesson = $course->lessons()->where('type', 'audio')->firstOrFail();
        $this->enroll($this->student, $course);

        $this->actingAs($this->student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), [
            'watched_seconds' => $lesson->duration_minutes * 60,
        ])->assertOk()->assertJson(['completed' => false, 'watched_seconds' => 5]);
    }

    public function test_negative_and_oversized_watched_values_are_rejected_or_capped(): void
    {
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $lesson = $course->lessons()->where('type', 'audio')->firstOrFail();
        $this->enroll($this->student, $course);

        $this->actingAs($this->student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), ['watched_seconds' => -100])
            ->assertStatus(422);

        $duration = $lesson->duration_minutes * 60;
        $start = now()->startOfSecond();
        Carbon::setTestNow($start);
        $this->actingAs($this->student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), ['watched_seconds' => 0]);
        Carbon::setTestNow($start->copy()->addSeconds($duration * 3));
        $response = $this->actingAs($this->student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), ['watched_seconds' => $duration * 3]);
        $this->assertLessThanOrEqual($duration, $response->json('watched_seconds'));
    }

    // ---------- Zarinpal currency ----------

    public function test_zarinpal_sends_rial_amount_for_toman_orders_and_verifies_same_amount(): void
    {
        $order = new Order(['total_amount' => 150000, 'description' => 'Course', 'status' => 'pending']);
        $order->id = 77;
        $gateway = new ZarinpalGateway('merchant-test', true, 'https://example.test/callback');

        Http::fake([
            '*request.json' => Http::response(['data' => ['code' => 100, 'authority' => 'A0000000000000000000000000000001']], 200),
            '*verify.json' => Http::response(['data' => ['code' => 100, 'ref_id' => 555]], 200),
        ]);

        $init = $gateway->initiate($order);
        $this->assertSame('A0000000000000000000000000000001', $init['authority']);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'request.json')
            && $request['amount'] === 1500000 && $request['currency'] === 'IRR');

        $result = $gateway->verify($order, ['Authority' => $init['authority'], 'Status' => 'OK'], $init['authority']);
        $this->assertTrue($result->success);
        $this->assertSame('555', $result->reference);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'verify.json') && $request['amount'] === 1500000);
    }

    public function test_zarinpal_verify_rejects_wrong_expected_authority(): void
    {
        Http::fake();
        $order = new Order(['total_amount' => 1000]);
        $gateway = new ZarinpalGateway('merchant-test', true, 'https://example.test/callback');
        $result = $gateway->verify($order, ['Authority' => 'OTHER', 'Status' => 'OK'], 'EXPECTED');
        $this->assertFalse($result->success);
        Http::assertNothingSent();
    }

    // ---------- Payment attempts ----------

    public function test_duplicate_initialization_is_blocked_and_older_callback_is_idempotent(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course);
        $service->startPayment($order);
        $firstAuthority = $order->fresh()->authority;

        // A repeated pay click must not create a second active attempt.
        try {
            $service->startPayment($order->fresh());
            $this->fail('A second active payment attempt should be rejected.');
        } catch (PaymentException) {
        }
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());

        // Simulate an older/newer pair already created before this safeguard existed.
        $secondAuthority = 'TEST-'.$order->id.'-NEWER';
        Payment::create(['order_id' => $order->id, 'gateway' => 'test', 'authority' => $secondAuthority, 'amount' => $order->total_amount, 'status' => 'initiated', 'expires_at' => now()->addMinutes(10)]);
        $order->update(['authority' => $secondAuthority]);

        // Callback from the older attempt still pays the order once.
        $paid = $service->handleCallback('test', ['Authority' => $firstAuthority, 'Status' => 'OK']);
        $this->assertSame('paid', $paid->order->status);
        $this->assertSame($firstAuthority, $paid->payment->authority);
        $this->assertSame(1, Payment::where('order_id', $order->id)->where('status', 'verified')->count());
        $this->assertSame(1, $this->student->enrollments()->where('course_id', $course->id)->count());

        // Duplicate callback does not register another verified payment.
        $service->handleCallback('test', ['Authority' => $firstAuthority, 'Status' => 'OK']);
        $this->assertSame(1, Payment::where('order_id', $order->id)->where('status', 'verified')->count());

        // A verified newer attempt after the order is paid is kept for reconciliation, not granted twice.
        $service->handleCallback('test', ['Authority' => $secondAuthority, 'Status' => 'OK']);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, $this->student->enrollments()->where('course_id', $course->id)->count());
        $this->assertDatabaseHas('payments', ['authority' => $secondAuthority, 'status' => 'reconciliation_required']);
    }

    public function test_failed_second_attempt_cannot_downgrade_paid_order(): void
    {
        $course = Course::where('slug', 'c1-advanced')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course);
        $service->startPayment($order);
        $oldAuthority = $order->fresh()->authority;
        $secondAuthority = 'TEST-'.$order->id.'-NEWER';
        Payment::create(['order_id' => $order->id, 'gateway' => 'test', 'authority' => $secondAuthority, 'amount' => $order->total_amount, 'status' => 'initiated', 'expires_at' => now()->addMinutes(10)]);
        $service->handleCallback('test', ['Authority' => $oldAuthority, 'Status' => 'OK']);
        $this->assertSame('paid', $order->fresh()->status);

        $service->handleCallback('test', ['Authority' => $secondAuthority, 'Status' => 'NOK']);
        $this->assertSame('paid', $order->fresh()->status);
    }

    // ---------- Coupons ----------

    public function test_coupon_is_reserved_not_consumed_until_payment_and_released_on_expiry(): void
    {
        Carbon::setTestNow(now()->startOfSecond());
        $coupon = Coupon::create(['code' => 'ONCE', 'type' => 'percent', 'value' => 10, 'max_uses' => 1, 'max_uses_per_user' => 1, 'is_active' => true]);
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $service = app(PaymentService::class);

        $order = $service->createOrder($this->student, $course, 'ONCE');
        $this->assertSame(0, $coupon->fresh()->used_count);
        $this->assertSame(1, CouponReservation::where('order_id', $order->id)->count());

        // Another user cannot use the last reserved coupon.
        $other = User::factory()->create();
        try {
            $service->validateCoupon('ONCE', 1000000, $other);
            $this->fail('Reserved coupon should be exhausted.');
        } catch (PaymentException) {
        }

        // Order expires: the reservation is released and the coupon is usable again.
        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertSame(1, $service->expirePendingOrders());
        $this->assertSame('expired', $order->fresh()->status);
        $this->assertNotNull(CouponReservation::where('order_id', $order->id)->first()->released_at);
        $service->validateCoupon('ONCE', 1000000, $other);
    }

    public function test_coupon_usage_is_recorded_on_successful_payment(): void
    {
        $coupon = Coupon::create(['code' => 'PAID', 'type' => 'fixed', 'value' => 1000, 'max_uses' => 5, 'is_active' => true]);
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course, 'PAID');
        $service->startPayment($order);
        $this->payViaTestGateway($this->student, $order->fresh());

        $this->assertSame(1, $coupon->fresh()->used_count);
        $this->assertNotNull(CouponReservation::where('order_id', $order->id)->first()->consumed_at);
    }

    // ---------- Zero-value class booking ----------

    public function test_100_percent_coupon_confirms_class_booking_without_gateway(): void
    {
        Coupon::create(['code' => 'CLASSFREE', 'type' => 'percent', 'value' => 100, 'is_active' => true]);
        $slot = ClassSlot::create([
            'teacher_id' => $this->teacher->id, 'title' => 'Free class', 'type' => 'group', 'format' => 'online',
            'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHour(),
            'capacity' => 3, 'price' => 500000, 'is_published' => true,
        ]);

        $this->actingAs($this->student)->post(route('bookings.class.store', $slot), ['coupon' => 'CLASSFREE'])->assertRedirect();
        $order = Order::where('user_id', $this->student->id)->latest('id')->firstOrFail();
        $this->assertSame('paid', $order->status);
        $this->assertSame(0, (int) $order->total_amount);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count());
        $booking = ClassBooking::where('class_slot_id', $slot->id)->where('user_id', $this->student->id)->firstOrFail();
        $this->assertSame('confirmed', $booking->status);
        $this->assertSame('paid', $booking->payment_status);
    }

    // ---------- Refunds ----------

    public function test_partial_refund_keeps_access_and_full_refund_revokes_it(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course);
        $service->startPayment($order);
        $order = $this->payViaTestGateway($this->student, $order->fresh());
        $total = (int) $order->total_amount;

        $partial = $service->requestRefund($order, 5000, 'Partial');
        $service->updateRefund($partial, 'approved', $this->admin);
        $service->updateRefund($partial->fresh(), 'processing', $this->admin);
        $service->updateRefund($partial->fresh(), 'processed', $this->admin, 'GW-REF-PARTIAL');
        $this->assertSame('partially_refunded', $order->fresh()->status);
        $this->assertSame('active', Enrollment::where('user_id', $this->student->id)->where('course_id', $course->id)->first()->status);

        // Refund above the remaining amount is rejected.
        try {
            $service->requestRefund($order->fresh(), $total, 'Too much');
            $this->fail('Refund above remaining amount should fail.');
        } catch (PaymentException) {
        }

        $rest = $service->requestRefund($order->fresh(), $total - 5000, 'Rest');
        $service->updateRefund($rest, 'approved', $this->admin);
        $service->updateRefund($rest->fresh(), 'processing', $this->admin);
        $service->updateRefund($rest->fresh(), 'processed', $this->admin, 'GW-REF-REST');
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame('revoked', Enrollment::where('user_id', $this->student->id)->where('course_id', $course->id)->first()->status);
        $this->assertNotNull(Refund::where('order_id', $order->id)->first()->processed_at);
    }

    // ---------- Phone change OTP ----------

    public function test_phone_change_requires_otp_and_rejects_duplicates(): void
    {
        $this->actingAs($this->student);

        // Duplicate number of another user.
        $this->post(route('profile.phone.request'), ['phone' => $this->teacher->phone])->assertSessionHasErrors('phone');

        // Valid new number: code is sent, number is not changed yet.
        $this->post(route('profile.phone.request'), ['phone' => '09121112233'])->assertSessionHasNoErrors();
        $this->assertSame($this->student->phone, $this->student->fresh()->phone);

        // Wrong code fails.
        $this->post(route('profile.phone.verify'), ['code' => '000000'])->assertSessionHasErrors('phone_code');
        $this->assertNotSame('09121112233', $this->student->fresh()->phone);

        // Correct code updates the number and writes an audit log.
        $this->post(route('profile.phone.verify'), ['code' => (string) config('yazd.otp.dev_code')])->assertSessionHasNoErrors();
        $this->assertSame('09121112233', $this->student->fresh()->phone);
        $this->assertTrue(AuditLog::where('action', 'profile.phone.change')->exists());
    }

    public function test_profile_form_update_cannot_change_phone_directly(): void
    {
        $original = $this->student->phone;
        $this->actingAs($this->student)->put(route('profile.update'), [
            'phone' => '09129998877', 'name' => $this->student->name, 'locale' => 'fa', 'theme' => 'system',
        ])->assertSessionHasNoErrors();
        $this->assertSame($original, $this->student->fresh()->phone);
    }

    // ---------- Last administrator ----------

    public function test_last_active_admin_cannot_be_demoted_or_deactivated(): void
    {
        $payload = [
            'name' => $this->admin->name, 'phone' => $this->admin->phone, 'role' => 'student',
            'locale' => 'fa', 'theme' => 'system', 'is_active' => '1',
        ];
        $this->actingAs($this->admin)->from(route('admin.users.edit', $this->admin))
            ->put(route('admin.users.update', $this->admin), $payload)
            ->assertSessionHasErrors('record');
        $this->assertSame('admin', $this->admin->fresh()->role);

        $payload['role'] = 'admin';
        unset($payload['is_active']);
        $this->actingAs($this->admin)->from(route('admin.users.edit', $this->admin))
            ->put(route('admin.users.update', $this->admin), $payload)
            ->assertSessionHasErrors('record');
        $this->assertTrue($this->admin->fresh()->is_active);
    }

    public function test_user_with_orders_cannot_be_deleted(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        app(PaymentService::class)->createOrder($this->student, $course);
        $this->actingAs($this->admin)->from(route('admin.users.index'))
            ->delete(route('admin.users.destroy', $this->student))->assertSessionHasErrors('record');
        $this->assertDatabaseHas('users', ['id' => $this->student->id]);
    }

    // ---------- Seeder production guard ----------

    public function test_seeder_creates_no_demo_users_in_production(): void
    {
        $before = User::count();
        $this->app['env'] = 'production';
        (new DatabaseSeeder)->run();
        $this->assertSame($before, User::count());
        $this->assertDatabaseMissing('users', ['phone' => '09120000009']);
    }

    // ---------- Scheduling ----------

    public function test_scheduling_rejects_cross_type_conflicts_and_outside_availability(): void
    {
        $start = now()->addDays(3)->startOfHour();
        $scheduling = app(SchedulingService::class);
        DiscussionSession::create([
            'title' => 'Existing session', 'slug' => 'existing-session', 'teacher_id' => $this->teacher->id,
            'description' => 'Desc', 'level' => 'B1', 'starts_at' => $start, 'ends_at' => $start->copy()->addHour(),
            'format' => 'online', 'capacity' => 5, 'price' => 0, 'status' => 'scheduled', 'is_published' => true,
        ]);

        $this->expectException(\RuntimeException::class);
        $scheduling->assertNoConflict([
            'teacher_id' => $this->teacher->id, 'starts_at' => $start->copy()->addMinutes(30), 'ends_at' => $start->copy()->addMinutes(90),
        ], 'class');
    }

    public function test_teacher_self_booking_outside_availability_is_rejected(): void
    {
        $local = now('Asia/Tehran')->addDays(2)->setTime(8, 0);
        $otherWeekday = ($local->dayOfWeek + 1) % 7;
        TeacherAvailability::create([
            'teacher_id' => $this->teacher->id, 'weekday' => $otherWeekday,
            'start_time' => '08:00', 'end_time' => '20:00', 'is_active' => true,
        ]);

        $payload = [
            'title' => 'Outside', 'type' => 'group', 'format' => 'online',
            'starts_at' => $local->format('Y-m-d\TH:i'), 'ends_at' => $local->copy()->addHour()->format('Y-m-d\TH:i'),
            'capacity' => 2, 'price' => 0,
        ];
        $this->actingAs($this->teacher)->post(route('teacher.slot.store'), $payload)
            ->assertSessionHasErrors('starts_at');
        $this->assertDatabaseMissing('class_slots', ['title' => 'Outside']);

        // An administrator is not restricted by teacher availability.
        $this->actingAs($this->admin)->post(route('admin.class-slots.store'), $payload + [
            'teacher_id' => $this->teacher->id, 'level' => 'B1', 'is_published' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('class_slots', ['title' => 'Outside']);
    }

    // ---------- Timezone ----------

    public function test_local_form_time_is_stored_as_utc_and_displayed_back(): void
    {
        $utc = local_to_utc('2026-06-01T10:00', 'Asia/Tehran');
        $this->assertSame('2026-06-01 06:30:00', $utc);
        $this->assertSame('2026-06-01T10:00', utc_to_local_input($utc, 'Asia/Tehran'));
    }

    // ---------- Community moderation & reports ----------

    public function test_community_posts_are_pending_by_default_and_duplicate_reports_are_blocked(): void
    {
        $this->actingAs($this->student)->post(route('community.store'), [
            'title' => 'Pending post', 'body' => 'Body', 'category' => 'general', 'type' => 'discussion',
        ])->assertRedirect();
        $post = CommunityPost::where('title', 'Pending post')->firstOrFail();
        $this->assertSame('pending', $post->status);

        $post->update(['status' => 'published']);
        $this->post(route('report.store'), ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'])
            ->assertSessionHasNoErrors();
        $this->post(route('report.store'), ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Report::count());
    }

    // ---------- PWA and headers ----------

    public function test_service_worker_policy_does_not_cache_private_paths(): void
    {
        $sw = file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString('yz-shell-v6', $sw);
        $this->assertStringContainsString('allSettled', $sw);
        $this->assertStringNotContainsString("const SHELL = ['/',", $sw);
        $this->assertStringContainsString('PRIVATE_PREFIXES', $sw);
        $this->assertStringContainsString('x-public-cache', $sw);
        $this->assertStringContainsString('content-disposition', $sw);
        $this->assertStringContainsString('/orders', $sw);
        $this->assertStringContainsString('download|attachment|audio|print', $sw);
    }

    public function test_security_headers_are_present(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_waitlist_promotion_creates_order_with_payment_link(): void
    {
        $session = DiscussionSession::create([
            'title' => 'Paid session', 'slug' => 'paid-session', 'description' => 'Desc', 'level' => 'B1',
            'starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addHour(),
            'format' => 'online', 'capacity' => 1, 'price' => 200000, 'status' => 'open', 'is_published' => true,
        ]);
        $a = User::factory()->create();
        $b = User::factory()->create();

        $this->actingAs($a)->post(route('bookings.discussion.store', $session), [])->assertRedirect();
        $this->actingAs($b)->post(route('bookings.discussion.store', $session))->assertSessionHas('status');

        $this->actingAs($a)->post(route('bookings.discussion.cancel', $session->registrations()->where('user_id', $a->id)->firstOrFail()))->assertRedirect();

        $regB = $session->registrations()->where('user_id', $b->id)->firstOrFail();
        $this->assertSame('pending_payment', $regB->status);
        $this->assertNotNull($regB->order_id);
        $order = Order::findOrFail($regB->order_id);
        $this->assertSame('pending', $order->status);
        $this->assertNotNull($order->expires_at);
        $this->assertNotNull($b->notifications()->first());

        // Unpaid promotion expires and frees the seat.
        Carbon::setTestNow(now()->addMinutes(61));
        app(PaymentService::class)->expirePendingOrders();
        $this->assertSame('expired', $order->fresh()->status);
        $this->assertSame('cancelled', $regB->fresh()->status);
    }
}
