<?php

namespace Tests\Feature;

use App\Exceptions\OtpException;
use App\Exceptions\PaymentException;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\Course;
use App\Models\DiscussionSession;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\LearningResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use App\Services\ExerciseService;
use App\Services\OtpService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FinalReleaseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['yazd.payment.gateway' => 'test', 'yazd.otp.dev_code' => '123456']);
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

    public function test_late_callback_for_expired_order_does_not_grant_access_and_is_recorded_for_reconciliation(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course);
        $service->startPayment($order);
        $authority = $order->fresh()->authority;

        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertSame(1, $service->expirePendingOrders());
        $this->assertSame('expired', $order->fresh()->status);

        $result = $service->handleCallback('test', ['Authority' => $authority, 'Status' => 'OK']);
        $this->assertSame('expired', $result->order->status);
        $this->assertSame($authority, $result->payment->authority);
        $this->assertSame(0, Enrollment::where('user_id', $this->student->id)->where('course_id', $course->id)->count());
        $this->assertDatabaseHas('payments', ['authority' => $authority, 'status' => 'reconciliation_required']);
        $this->assertGreaterThan(0, $this->admin->notifications()->count());

        // Duplicate callback stays idempotent and does not add more admin alerts.
        $before = $this->admin->notifications()->count();
        $service->handleCallback('test', ['Authority' => $authority, 'Status' => 'OK']);
        $this->assertSame($before, $this->admin->notifications()->count());
    }

    public function test_cancelled_or_expired_zero_value_order_is_never_marked_paid(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $order = new Order(['user_id' => $this->student->id, 'orderable_type' => Course::class, 'orderable_id' => $course->id, 'description' => 'zero', 'amount' => 100, 'discount_amount' => 100, 'total_amount' => 0, 'status' => 'cancelled', 'expires_at' => now()->addMinutes(10)]);
        $order->save();

        try {
            app(PaymentService::class)->completeZeroValueOrder($order);
            $this->fail('Cancelled zero-value order must not become paid.');
        } catch (PaymentException) {
        }
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(0, Enrollment::count());

        $expired = $order->replicate();
        $expired->status = 'pending';
        $expired->expires_at = now()->subMinute();
        $expired->save();
        try {
            app(PaymentService::class)->completeZeroValueOrder($expired);
            $this->fail('Expired zero-value order must not become paid.');
        } catch (PaymentException) {
        }
        $this->assertNotSame('paid', $expired->fresh()->status);
    }

    public function test_refund_overallocation_and_backwards_transition_are_rejected(): void
    {
        $course = Course::where('slug', 'c1-advanced')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course);
        $service->startPayment($order);
        $order = $service->handleCallback('test', ['Authority' => $order->fresh()->authority, 'Status' => 'OK'])->order;
        $total = (int) $order->total_amount;

        $first = $service->requestRefund($order, 50000, 'Partial');
        try {
            $service->requestRefund($order, $total, 'Over allocate');
            $this->fail('Outstanding refund requests must reserve refundable amount.');
        } catch (PaymentException) {
        }

        $service->updateRefund($first, 'approved', $this->admin);
        $service->updateRefund($first->fresh(), 'processing', $this->admin);
        $service->updateRefund($first->fresh(), 'processed', $this->admin, 'GW-REF-1');
        $this->assertSame('partially_refunded', $order->fresh()->status);

        try {
            $service->updateRefund($first->fresh(), 'requested', $this->admin);
            $this->fail('Processed refund must not move backwards.');
        } catch (PaymentException) {
        }
        $this->assertSame('processed', $first->fresh()->status);
        $this->assertSame('partially_refunded', $order->fresh()->status);
    }

    public function test_waitlist_promotion_is_not_reactivated_by_late_callback(): void
    {
        $session = DiscussionSession::create([
            'title' => 'Paid late callback', 'slug' => 'paid-late-callback', 'description' => 'Desc', 'level' => 'B1',
            'teacher_id' => $this->teacher->id, 'starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addHour(),
            'format' => 'online', 'capacity' => 1, 'price' => 200000, 'status' => 'open', 'is_published' => true,
        ]);
        $a = User::factory()->create();
        $b = User::factory()->create();

        $this->actingAs($a)->post(route('bookings.discussion.store', $session))->assertRedirect();
        $orderA = Order::where('user_id', $a->id)->latest('id')->firstOrFail();
        $authorityA = $orderA->fresh()->authority;
        $this->actingAs($b)->post(route('bookings.discussion.store', $session))->assertSessionHas('status');

        Carbon::setTestNow(now()->addMinutes(31));
        app(PaymentService::class)->expirePendingOrders();

        $this->assertSame('cancelled', $session->registrations()->where('user_id', $a->id)->firstOrFail()->status);
        $regB = $session->registrations()->where('user_id', $b->id)->firstOrFail();
        $this->assertSame('pending_payment', $regB->status);
        $this->assertNotNull($regB->order_id);

        // The old successful callback arrives late. It must not reactivate A or exceed capacity.
        app(PaymentService::class)->handleCallback('test', ['Authority' => $authorityA, 'Status' => 'OK']);

        $this->assertSame('cancelled', $session->registrations()->where('user_id', $a->id)->firstOrFail()->status);
        $this->assertSame('pending_payment', $session->registrations()->where('user_id', $b->id)->firstOrFail()->status);
        $this->assertSame('pending', Order::findOrFail($regB->order_id)->status);
        $this->assertSame('reconciliation_required', Payment::where('authority', $authorityA)->firstOrFail()->status);
        $this->assertSame(1, $session->occupiedCount());
    }

    public function test_paid_resource_detail_hides_body_and_media_from_guests_and_non_enrolled_users(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('media/paid-secret.pdf', 'secret');
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $resource = LearningResource::create([
            'title' => 'Paid guide', 'slug' => 'paid-guide-final', 'type' => 'pdf', 'course_id' => $course->id,
            'summary' => 'Public summary only', 'body' => 'SECRET-BODY-TEXT',
            'media_url' => 'https://example.com/private-media-file.pdf', 'file_path' => 'media/paid-secret.pdf',
            'is_free' => false, 'is_published' => true,
        ]);

        $this->get(route('resources.show', $resource->slug))->assertOk()->assertSee('Public summary only')->assertDontSee('SECRET-BODY-TEXT')->assertDontSee('private-media-file.pdf');
        $this->actingAs($this->student)->get(route('resources.show', $resource->slug))->assertOk()->assertDontSee('SECRET-BODY-TEXT')->assertDontSee('private-media-file.pdf');

        $this->enroll($this->student, $course);
        // Paid resources never expose a public external URL, even to enrolled learners.
        $this->actingAs($this->student)->get(route('resources.show', $resource->slug))->assertOk()->assertSee('SECRET-BODY-TEXT')->assertDontSee('private-media-file.pdf');
    }

    public function test_paid_resource_legacy_public_file_has_no_public_download_fallback(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('public')->put('legacy/paid.pdf', 'legacy');
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $resource = LearningResource::create([
            'title' => 'Legacy paid', 'slug' => 'legacy-paid', 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'legacy/paid.pdf', 'is_free' => false, 'is_published' => true,
        ]);

        $this->actingAs($this->admin)->get(route('resources.download', $resource->slug))->assertNotFound();
    }

    public function test_unpublished_course_blocks_direct_lesson_progress_and_attachment_urls(): void
    {
        Storage::fake('local');
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $this->enroll($this->student, $course);
        $lesson = $course->lessons()->firstOrFail();
        $lesson->update(['downloadable' => true, 'attachment_path' => 'media/lesson.pdf']);
        Storage::disk('local')->put('media/lesson.pdf', 'file');
        $course->update(['status' => 'draft']);

        $this->actingAs($this->student)->get(route('learn.lesson', [$course->slug, $lesson->id]))->assertNotFound();
        $this->actingAs($this->student)->post(route('learn.progress', [$course->slug, $lesson->id]), ['complete' => 1])->assertNotFound();
        $this->actingAs($this->student)->get(route('learn.attachment', [$course->slug, $lesson->id]))->assertNotFound();
        $this->actingAs($this->student)->get(route('learn.course', $course->slug))->assertNotFound();

        // Explicit preview rule: admin or course teacher may preview, other users may not.
        $this->actingAs($this->admin)->get(route('learn.lesson', [$course->slug, $lesson->id]))->assertOk();
        $other = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($other)->get(route('learn.lesson', [$course->slug, $lesson->id]))->assertNotFound();
    }

    public function test_lesson_page_receives_progress_summary(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $this->enroll($this->student, $course);
        $lesson = $course->lessons()->firstOrFail();
        $this->actingAs($this->student)->get(route('learn.lesson', [$course->slug, $lesson->id]))
            ->assertOk()->assertSee('data-course-progress-text', false);
    }

    public function test_feature_flags_block_direct_course_mutations_and_pages(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        Setting::put('feature_courses', '0', 'feature');

        $this->actingAs($this->student)->get(route('courses.show', $course->slug))->assertNotFound();
        $this->actingAs($this->student)->post(route('courses.enroll', $course->slug))->assertNotFound();
        $this->actingAs($this->student)->get(route('exercises.index'))->assertNotFound();
        $this->actingAs($this->student)->post(route('reviews.store', $course->slug), ['rating' => 5])->assertNotFound();

        Setting::put('feature_courses', '1', 'feature');
    }

    public function test_otp_send_quota_is_not_reset_by_successful_login(): void
    {
        config(['yazd.otp.sends_per_hour' => 1, 'yazd.otp.resend_cooldown_seconds' => 0]);
        $service = app(OtpService::class);
        $service->send('09121113333');
        $service->verify('09121113333', '123456');

        $this->expectException(OtpException::class);
        $service->send('09121113333');
    }

    public function test_registration_closed_blocks_new_accounts_but_allows_existing_users(): void
    {
        Setting::put('registration_open', '0', 'feature');

        $this->post(route('auth.send'), ['phone' => '09121113334']);
        $this->post(route('auth.verify.submit'), ['code' => '123456'])->assertSessionHasErrors('code');
        $this->assertDatabaseMissing('users', ['phone' => '09121113334']);

        $this->post(route('auth.send'), ['phone' => $this->student->phone]);
        $this->post(route('auth.verify.submit'), ['code' => '123456'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    public function test_attempt_binding_and_finalized_attempt_immutability(): void
    {
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $this->enroll($this->student, $course);
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();
        $other = Exercise::create(['title' => 'Other exercise', 'slug' => 'other-exercise', 'type' => 'grammar', 'level' => 'B1', 'difficulty' => 'easy', 'is_published' => true]);
        $service = app(ExerciseService::class);

        $inProgress = $service->startAttempt($this->student, $other);
        try {
            $service->submit($this->student, $exercise, [], $inProgress->id);
            $this->fail('Attempt from another exercise must be rejected.');
        } catch (ValidationException) {
        }

        $started = $service->startAttempt($this->student, $exercise);
        $first = $service->submit($this->student, $exercise, [], $started->id)['attempt'];
        $this->assertSame('graded', $first->status);
        $repeat = $service->submit($this->student, $exercise, [], $first->id);
        $this->assertTrue($repeat['already']);
        $this->assertSame('graded', $repeat['attempt']->status);
        $this->assertSame(1, ExerciseAttempt::where('exercise_id', $exercise->id)->where('user_id', $this->student->id)->count());
    }

    public function test_manual_grading_hides_answer_key_until_authorized_teacher_grades(): void
    {
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $this->enroll($this->student, $course);
        $exercise = Exercise::create([
            'course_id' => $course->id, 'created_by' => $this->teacher->id, 'title' => 'Essay task', 'slug' => 'essay-task-final',
            'type' => 'grammar', 'level' => 'B1', 'difficulty' => 'medium', 'is_published' => true,
        ]);
        $question = Question::create(['exercise_id' => $exercise->id, 'type' => 'essay', 'question' => 'Explain the rule.', 'correct_answer' => 'SECRET-MODEL-ANSWER', 'explanation' => 'SECRET-EXPLANATION-TEXT', 'points' => 10, 'position' => 1]);

        $service = app(ExerciseService::class);
        $started = $service->startAttempt($this->student, $exercise);
        $attempt = $service->submit($this->student, $exercise, [$question->id => 'My answer'], $started->id)['attempt'];
        $this->assertSame('submitted', $attempt->status);
        $this->assertTrue($attempt->needs_manual_grading);

        $this->actingAs($this->student)->get(route('exercises.result', $attempt))
            ->assertOk()->assertDontSee('SECRET-MODEL-ANSWER')->assertDontSee('SECRET-EXPLANATION-TEXT');

        $otherTeacher = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($otherTeacher)->post(route('teacher.exercise-attempts.grade', $attempt), ['score' => 5, 'feedback' => 'No'])->assertForbidden();

        $this->actingAs($this->teacher)->post(route('teacher.exercise-attempts.grade', $attempt), ['score' => 8, 'feedback' => 'Good work'])->assertSessionHasNoErrors();
        $graded = $attempt->fresh();
        $this->assertSame('graded', $graded->status);
        $this->assertSame(8.0, (float) $graded->score);
        $this->actingAs($this->student)->get(route('exercises.result', $graded))
            ->assertOk()->assertSee('SECRET-MODEL-ANSWER')->assertSee('SECRET-EXPLANATION-TEXT')->assertSee('Good work');
    }

    public function test_time_limited_exercise_blocks_late_submission_and_unknown_question_ids(): void
    {
        $exercise = Exercise::create(['title' => 'Timed quiz', 'slug' => 'timed-quiz-final', 'type' => 'grammar', 'level' => 'B1', 'difficulty' => 'easy', 'time_limit_minutes' => 1, 'is_published' => true]);
        $q = Question::create(['exercise_id' => $exercise->id, 'type' => 'fill_blank', 'question' => 'I ___ a student.', 'correct_answer' => 'am', 'points' => 1, 'position' => 1]);

        $this->actingAs($this->student)->get(route('exercises.show', $exercise->slug))->assertOk();
        $this->assertDatabaseCount('exercise_attempts', 0);
        $this->actingAs($this->student)->post(route('exercises.start', $exercise->slug))->assertRedirect(route('exercises.show', $exercise->slug));
        $attempt = ExerciseAttempt::where('exercise_id', $exercise->id)->where('user_id', $this->student->id)->firstOrFail();
        $this->assertSame('in_progress', $attempt->status);
        // Refresh resumes the same attempt and does not create a second one.
        $this->actingAs($this->student)->get(route('exercises.show', $exercise->slug))->assertOk();
        $this->assertDatabaseCount('exercise_attempts', 1);

        $this->actingAs($this->student)->post(route('exercises.submit', $exercise->slug), ['attempt_id' => $attempt->id, 'answers' => [999999 => 'x']])
            ->assertSessionHasErrors('answers');

        Carbon::setTestNow(now()->addMinutes(2));
        $this->actingAs($this->student)->post(route('exercises.submit', $exercise->slug), ['attempt_id' => $attempt->id, 'answers' => [$q->id => 'am']])
            ->assertSessionHasErrors('attempt_id');
        $this->assertSame('expired', $attempt->fresh()->status);
    }

    public function test_course_with_pending_order_is_archived_instead_of_deleted(): void
    {
        $course = Course::where('slug', 'c2-mastery')->firstOrFail();
        app(PaymentService::class)->createOrder($this->student, $course);
        $this->actingAs($this->admin)->delete(route('admin.courses.destroy', $course))->assertRedirect();
        $this->assertSame('archived', $course->fresh()->status);
    }

    public function test_class_with_booking_history_cannot_be_deleted(): void
    {
        $slot = ClassSlot::create([
            'teacher_id' => $this->teacher->id, 'title' => 'History class', 'type' => 'group', 'format' => 'online',
            'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHour(), 'capacity' => 2, 'price' => 0, 'is_published' => true,
        ]);
        $this->actingAs($this->student)->post(route('bookings.class.store', $slot))->assertRedirect();
        $this->assertTrue(ClassBooking::where('class_slot_id', $slot->id)->exists());
        $this->actingAs($this->admin)->delete(route('admin.class-slots.destroy', $slot))->assertSessionHasErrors('record');
        $this->assertDatabaseHas('class_slots', ['id' => $slot->id]);
    }

    public function test_invalid_placement_boundaries_do_not_partially_update_settings(): void
    {
        $defaults = config('yazd.public_defaults');
        $payload = [];
        foreach ($defaults as $key => $value) {
            $payload[$key] = $value;
        }
        $payload['site_name_fa'] = 'CHANGED-NAME';
        $payload['placement_boundaries'] = json_encode(['B1' => 'not-a-number', 'ZZ' => 10]);

        $this->actingAs($this->admin)->put(route('admin.settings.update'), $payload)->assertSessionHasErrors('placement_boundaries');
        $this->assertNotSame('CHANGED-NAME', site_setting('site_name_fa'));
        $this->assertSame($defaults['site_name_fa'], site_setting('site_name_fa'));
    }

    public function test_cache_headers_are_explicit_for_public_and_authenticated_pages(): void
    {
        $this->get(route('home'))->assertOk()->assertHeader('X-Public-Cache', '1')->assertHeaderMissing('X-Private-Response');

        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $this->actingAs($this->student)->get(route('courses.show', $course->slug))
            ->assertOk()
            ->assertHeader('X-Private-Response', '1')
            ->assertHeaderMissing('X-Public-Cache');
        $this->assertStringContainsString('no-store', (string) $this->actingAs($this->student)->get(route('courses.show', $course->slug))->headers->get('Cache-Control'));
    }

    public function test_database_config_is_php83_compatible_and_url_validation_blocks_script_schemes(): void
    {
        $config = file_get_contents(config_path('database.php'));
        $this->assertStringNotContainsString('use Pdo\\Mysql;', $config);
        $this->assertStringContainsString("class_exists('Pdo\\\\Mysql')", $config);
        $this->assertIsArray(config('database.connections.mysql.options'));

        $this->actingAs($this->admin)->post(route('admin.resources.store'), [
            'title' => 'Bad URL', 'type' => 'article', 'is_published' => '1', 'media_url' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('media_url');
    }
}
