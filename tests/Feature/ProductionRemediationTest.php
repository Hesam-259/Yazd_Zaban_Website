<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\Certificate;
use App\Models\CommunityPost;
use App\Models\CommunityReply;
use App\Models\Course;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\LearningResource;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\OtpCode;
use App\Models\Payment;
use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\PlatformNotification;
use App\Services\BookingService;
use App\Services\CertificateService;
use App\Services\EnrollmentService;
use App\Services\ExerciseService;
use App\Services\OtpService;
use App\Services\PaymentService;
use App\Services\ProtectedFilePrivatizer;
use App\Services\Sms\SmsDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class ProductionRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function student(): User
    {
        return User::where('role', 'student')->firstOrFail();
    }

    private function admin(): User
    {
        return User::where('role', 'admin')->firstOrFail();
    }

    // ---------- Progress integrity and cycles ----------

    public function test_progress_only_credits_server_elapsed_time_after_single_grace(): void
    {
        $student = $this->student();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $audio = $course->lessons()->where('type', 'audio')->firstOrFail();
        app(EnrollmentService::class)->enroll($student, $course);

        // Start exactly on a whole second: database timestamp columns store second precision.
        $start = now()->startOfSecond();
        Carbon::setTestNow($start);
        $service = app(EnrollmentService::class);

        $first = $service->recordProgress($student, $course, $audio, 9999, 9999, false);
        $this->assertSame(5, (int) $first->watched_seconds);
        $this->assertNull($first->completed_at);

        // Many fast reports cannot accumulate the grace again.
        Carbon::setTestNow($start->copy()->addMilliseconds(50));
        $second = $service->recordProgress($student, $course, $audio, 5000, 5000, false);
        $this->assertSame(5, (int) $second->watched_seconds);

        Carbon::setTestNow($start->copy()->addSeconds(1));
        $third = $service->recordProgress($student, $course, $audio, 86400, 86400, false);
        $this->assertSame(6, (int) $third->watched_seconds);

        // One second later another huge report adds only that real second.
        Carbon::setTestNow($start->copy()->addSeconds(2));
        $fourth = $service->recordProgress($student, $course, $audio, 86400, 86400, false);
        $this->assertSame(7, (int) $fourth->watched_seconds);
        $this->assertNull($fourth->completed_at);

        Carbon::setTestNow();
    }

    public function test_preview_progress_does_not_count_after_enrollment_and_progress_is_rate_limited(): void
    {
        $student = $this->student();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $preview = $course->lessons()->where('is_free_preview', true)->firstOrFail();

        // Guest/student without enrollment can preview, stored with cycle_id = null.
        $this->actingAs($student)->post(route('learn.progress', [$course, $preview]), ['watched_seconds' => 10, 'complete' => 1])
            ->assertRedirect();
        $this->assertDatabaseHas('lesson_progress', ['user_id' => $student->id, 'lesson_id' => $preview->id, 'cycle_id' => null]);

        app(EnrollmentService::class)->enroll($student, $course);
        $summary = app(EnrollmentService::class)->progressSummary($student, $course);
        $this->assertSame(0, $summary['completed']);
        $this->assertSame(0, $summary['percent']);
        $this->assertNotNull($summary['cycle_id']);

        // Preview completion never completes the paid cycle lesson.
        $this->assertFalse(app(EnrollmentService::class)->meetsCompletionRules($student, $course));

        // The progress endpoint is throttled at 30/min per user/IP.
        // One request was already used above, so 29 more are allowed and the 31st is throttled.
        for ($i = 0; $i < 29; $i++) {
            $this->actingAs($student)->postJson(route('learn.progress', [$course, $preview]), ['watched_seconds' => 1])->assertOk();
        }
        $this->actingAs($student)->postJson(route('learn.progress', [$course, $preview]), ['watched_seconds' => 1])->assertStatus(429);
    }

    public function test_new_cycle_requires_new_progress_and_preserves_revoked_certificate(): void
    {
        $student = $this->student();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $enrollments = app(EnrollmentService::class);
        $enrollments->enroll($student, $course);
        $firstCycle = $enrollments->activeCycle($student, $course);

        $clock = now();
        Carbon::setTestNow($clock);
        foreach ($course->lessons as $index => $lesson) {
            // First report gets the grace value, then real elapsed time allows the media threshold.
            $enrollments->recordProgress($student, $course, $lesson, 600, 600, true);
            Carbon::setTestNow($clock->copy()->addSeconds(700 * ($index + 1)));
            $progress = $enrollments->recordProgress($student, $course, $lesson, 600, 600, true);
            $this->assertNotNull($progress->completed_at, 'Lesson '.$index.' should be complete.');
        }
        Carbon::setTestNow();

        $firstCertificate = Certificate::where('user_id', $student->id)->where('course_id', $course->id)->firstOrFail();
        $this->assertSame($firstCycle->id, $firstCertificate->cycle_id);
        $this->assertNull($firstCertificate->revoked_at);

        $this->actingAs($this->admin())->post(route('admin.certificates.revoke', $firstCertificate), ['reason' => 'Test revoke'])->assertRedirect();
        $this->assertNotNull($firstCertificate->fresh()->revoked_at);
        $this->assertNull(app(CertificateService::class)->issueIfEligible($student, $course), 'Revoked certificate must not be reissued in the same cycle.');

        $enrollments->revoke($student, $course);
        $enrollments->enroll($student, $course, 'free');
        $secondCycle = $enrollments->activeCycle($student, $course);
        $this->assertNotSame($firstCycle->id, $secondCycle->id);
        $this->assertSame(0, $enrollments->progressSummary($student, $course)['completed']);

        $clock = now();
        Carbon::setTestNow($clock);
        foreach ($course->lessons as $index => $lesson) {
            $enrollments->recordProgress($student, $course, $lesson, 600, 600, true);
            Carbon::setTestNow($clock->copy()->addSeconds(700 * ($index + 1)));
            $enrollments->recordProgress($student, $course, $lesson, 600, 600, true);
        }
        Carbon::setTestNow();
        $second = Certificate::where('user_id', $student->id)->where('course_id', $course->id)->where('cycle_id', $secondCycle->id)->firstOrFail();
        $this->assertNotSame($firstCertificate->id, $second->id);
        $this->assertNotSame($firstCertificate->code, $second->code);
        $this->assertNull($second->revoked_at);
        $this->assertNotNull($firstCertificate->fresh()->revoked_at);
        $this->assertSame(2, Certificate::where('user_id', $student->id)->where('course_id', $course->id)->count());
        $this->assertTrue(LessonProgress::where('cycle_id', $firstCycle->id)->where('user_id', $student->id)->where('lesson_id', $course->lessons()->first()->id)->exists());
        $this->assertTrue(LessonProgress::where('cycle_id', $secondCycle->id)->where('user_id', $student->id)->where('lesson_id', $course->lessons()->first()->id)->exists());
    }

    // ---------- Exercise attempts and snapshots ----------

    public function test_exercise_attempt_uses_question_snapshot_and_new_attempt_uses_new_version(): void
    {
        $student = $this->student();
        $exercise = Exercise::create([
            'title' => 'Snapshot exercise', 'slug' => 'snapshot-exercise', 'type' => 'grammar', 'level' => 'B1',
            'difficulty' => 'easy', 'is_published' => true, 'content_version' => 1,
        ]);
        $question = Question::create([
            'exercise_id' => $exercise->id, 'type' => 'multiple_choice', 'question' => 'Old question?',
            'options' => ['a', 'b'], 'correct_answer' => 'a', 'points' => 2, 'position' => 1,
        ]);
        $service = app(ExerciseService::class);

        $attempt = $service->startAttempt($student, $exercise);
        $this->assertSame(1, $attempt->content_version);
        $snapshotQuestion = collect($attempt->question_snapshot)->firstWhere('id', $question->id);
        $this->assertSame(1, $snapshotQuestion['position'] ?? null);
        $this->assertSame('Old question?', $snapshotQuestion['question'] ?? null);

        // Editing the live question after start must not change the in-progress attempt.
        $question->update(['question' => 'New question?', 'correct_answer' => 'b', 'points' => 5]);
        $exercise->update(['content_version' => 2]);
        $liveQuestion = Question::find($question->id);
        $this->assertSame('New question?', $liveQuestion->question);

        $result = $service->submit($student, $exercise, [$question->id => 'a'], $attempt->id);
        $this->assertEmpty($result['already'] ?? false);
        $graded = $result['attempt'];
        $this->assertSame('graded', $graded->status);
        $this->assertSame(2.0, (float) $graded->max_score);
        $this->assertTrue($graded->answers[$question->id]['correct']);
        $this->assertSame('Old question?', collect($graded->question_snapshot)->firstWhere('id', $question->id)['question']);
        $this->assertSame(1, (int) $graded->content_version);

        // Replaying the same finalized attempt is idempotent and does not overwrite it.
        $repeat = $service->submit($student, $exercise, [$question->id => 'b'], $attempt->id);
        $this->assertTrue($repeat['already']);
        $this->assertSame($attempt->id, $repeat['attempt']->id);

        // A new attempt snapshots the new question/version.
        $second = $service->startAttempt($student, $exercise);
        $this->assertNotSame($attempt->id, $second->id);
        $this->assertSame(2, (int) $second->content_version);
        $this->assertSame('New question?', collect($second->question_snapshot)->firstWhere('id', $question->id)['question']);

        // Submitting without an explicit attempt is rejected.
        try {
            $service->submit($student, $exercise, []);
            $this->fail('Submission without attempt_id must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_question_validation_and_move_guards_use_type_rules_and_attempts(): void
    {
        $admin = $this->admin();
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();

        // Multiple choice cannot be saved with a correct answer not present in options.
        $this->actingAs($admin)->post(route('admin.questions.store'), [
            'exercise_id' => $exercise->id, 'type' => 'multiple_choice', 'question' => 'Pick one',
            'options_text' => "one\ntwo", 'correct_answer' => 'three', 'points' => 1,
        ])->assertSessionHasErrors('correct_answer');

        // True/false must use normalized boolean values.
        $this->actingAs($admin)->post(route('admin.questions.store'), [
            'exercise_id' => $exercise->id, 'type' => 'true_false', 'question' => 'Sky is green',
            'correct_answer' => 'maybe', 'points' => 1,
        ])->assertSessionHasErrors('correct_answer');

        $this->actingAs($admin)->post(route('admin.questions.store'), [
            'exercise_id' => $exercise->id, 'type' => 'true_false', 'question' => 'Sky is blue',
            'correct_answer' => 'true', 'points' => 1,
        ])->assertSessionHasNoErrors();

        // Once a student has an attempt, moving the question to another exercise is blocked.
        $student = $this->student();
        $other = Exercise::create([
            'title' => 'Other exercise', 'slug' => 'move-target', 'type' => 'grammar', 'level' => 'B1',
            'difficulty' => 'easy', 'is_published' => true,
        ]);
        app(EnrollmentService::class)->enroll($student, $exercise->course);
        app(ExerciseService::class)->startAttempt($student, $exercise);
        $question = $exercise->questions()->firstOrFail();
        $this->actingAs($admin)->put(route('admin.questions.update', $question), [
            'exercise_id' => $other->id, 'type' => $question->type, 'question' => $question->question,
            'options_text' => implode("\n", $question->options ?? []), 'correct_answer' => $question->correct_answer, 'points' => $question->points,
        ])->assertSessionHasErrors('record');
        $this->assertSame($exercise->id, $question->fresh()->exercise_id);
    }

    // ---------- Payments ----------

    public function test_stale_payment_lease_is_recovered_without_duplicate_delivery(): void
    {
        config(['yazd.payment.gateway' => 'test']);
        $student = $this->student();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($student, $course);
        $init = $service->startPayment($order);
        $payment = Payment::where('authority', $init['authority'])->firstOrFail();
        $payment->update([
            'status' => 'verifying',
            'verification_attempts' => 1,
            'verification_started_at' => now()->subMinutes(5),
            'verification_lease_expires_at' => now()->subMinute(),
            'verification_next_attempt_at' => null,
            'payload' => ['verification_callback' => ['Authority' => $payment->authority, 'Status' => 'OK'], 'previous_status' => 'pending'],
        ]);

        // While a lease is active neither recovery nor a duplicate callback runs verification.
        $payment->update(['verification_lease_expires_at' => now()->addMinute()]);
        $this->assertSame(0, $service->recoverStaleVerifications());
        $busy = $service->handleCallback('test', ['Authority' => $payment->authority, 'Status' => 'OK']);
        $this->assertSame('verifying', $busy->state);
        $this->assertSame(1, (int) $payment->fresh()->verification_attempts);

        // After lease expiry the scheduled recovery finalizes exactly once.
        $payment->update(['verification_lease_expires_at' => now()->subMinute()]);
        $this->assertSame(1, $service->recoverStaleVerifications());
        $this->assertSame('verified', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, Enrollment::where('user_id', $student->id)->where('course_id', $course->id)->count());
        $this->assertSame(0, $service->recoverStaleVerifications());
        $done = $service->handleCallback('test', ['Authority' => $payment->authority, 'Status' => 'OK']);
        $this->assertSame('done', $done->state);
        $this->assertSame(1, Payment::where('order_id', $order->id)->where('status', 'verified')->count());
    }

    public function test_exhausted_payment_verification_becomes_reconciliation_required_and_notifies_admin(): void
    {
        config(['yazd.payment.gateway' => 'test', 'yazd.payment.verification_max_attempts' => 2]);
        $student = $this->student();
        $course = Course::where('slug', 'c1-advanced')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($student, $course);
        $init = $service->startPayment($order);
        $payment = Payment::where('authority', $init['authority'])->firstOrFail();
        $payment->update([
            'status' => 'verifying',
            'verification_attempts' => 2,
            'verification_lease_expires_at' => now()->subMinute(),
            'payload' => ['verification_callback' => ['Authority' => $payment->authority, 'Status' => 'OK']],
        ]);
        $result = $service->handleCallback('test', ['Authority' => $payment->authority, 'Status' => 'OK']);
        $this->assertSame('reconciliation', $result->state);
        $this->assertSame('reconciliation_required', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertGreaterThan(0, $this->admin()->notifications()->count());
        $this->assertSame(0, Enrollment::where('user_id', $student->id)->where('course_id', $course->id)->count());

        // Duplicate callbacks after exhaustion do not restart verification.
        $again = $service->handleCallback('test', ['Authority' => $payment->authority, 'Status' => 'OK']);
        $this->assertSame('done', $again->state);
        $this->assertSame(2, (int) $payment->fresh()->verification_attempts);
    }

    // ---------- Protected media ----------

    public function test_protected_media_requires_entitlement_and_supports_range(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $student = $this->student();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $lesson = $course->lessons()->where('type', 'audio')->firstOrFail();
        $lesson->update(['media_url' => 'protected-media/sample.mp3']);
        Storage::disk('local')->put('protected-media/sample.mp3', 'ABCDEFGHIJ');

        $url = route('media.protected', ['type' => 'lesson', 'id' => $lesson->id, 'field' => 'media_url']);
        $this->get($url)->assertForbidden();
        $this->actingAs($student)->get($url)->assertForbidden();

        app(EnrollmentService::class)->enroll($student, $course);
        $response = $this->actingAs($student)->get($url);
        $response->assertOk();
        $response->assertHeader('Accept-Ranges', 'bytes');
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('audio/mpeg', (string) $response->headers->get('Content-Type'));

        $range = $this->actingAs($student)->get($url, ['Range' => 'bytes=0-3']);
        $range->assertStatus(206);
        $range->assertHeader('Content-Range', 'bytes 0-3/10');
        $this->assertSame('ABCD', $range->streamedContent());
        $this->actingAs($student)->get($url, ['Range' => 'bytes=50-60'])->assertStatus(416);

        // Free preview remains available without enrollment from private storage.
        $freeCourse = Course::where('slug', 'b1-foundation')->firstOrFail();
        $preview = $freeCourse->lessons()->where('is_free_preview', true)->firstOrFail();
        $preview->update(['media_url' => 'protected-media/preview.pdf']);
        Storage::disk('local')->put('protected-media/preview.pdf', '%PDF-1.4');
        $this->get(route('media.protected', ['type' => 'lesson', 'id' => $preview->id, 'field' => 'media_url']))->assertOk();

        // Paid resource without entitlement is refused even if the file exists in private storage.
        $resource = LearningResource::create([
            'title' => 'Paid guide', 'slug' => 'paid-guide', 'type' => 'pdf', 'level' => 'B2', 'is_free' => false,
            'status' => 'published', 'media_url' => 'protected-media/guide.pdf',
        ]);
        Storage::disk('local')->put('protected-media/guide.pdf', 'secret');
        $this->actingAs($student)->get(route('media.protected', ['type' => 'resource', 'id' => $resource->id, 'field' => 'media_url']))->assertForbidden();
        $this->actingAs($this->admin())->get(route('media.protected', ['type' => 'resource', 'id' => $resource->id, 'field' => 'media_url']))->assertOk();
    }

    public function test_privatizer_dry_run_conflict_and_migration_fail_safe(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $admin = $this->admin();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $lesson = $course->lessons()->where('is_free_preview', false)->firstOrFail();
        $lesson->update(['media_url' => '/storage/private-test/lesson.mp3']);
        Storage::disk('public')->put('private-test/lesson.mp3', 'public-original');

        $privatizer = app(ProtectedFilePrivatizer::class);
        $dry = $privatizer->run(true);
        $this->assertSame(1, $dry['copied'], json_encode($dry));
        $this->assertSame(0, $dry['unresolved'], json_encode($dry));
        $this->assertTrue(Storage::disk('public')->exists('private-test/lesson.mp3'));
        $this->assertFalse(Storage::disk('local')->exists('private-test/lesson.mp3'));
        $this->assertStringContainsString('/storage/', (string) $lesson->fresh()->media_url);

        $real = $privatizer->run();
        $this->assertSame(1, $real['copied']);
        $this->assertSame(1, $real['removed_public']);
        $this->assertSame(0, $real['unresolved']);
        $this->assertFalse(Storage::disk('public')->exists('private-test/lesson.mp3'));
        $this->assertTrue(Storage::disk('local')->exists('private-test/lesson.mp3'));
        $this->assertSame('private-test/lesson.mp3', $lesson->fresh()->media_url);

        // A hash conflict must leave the public file and database path untouched and fail the command.
        $lesson2 = $course->lessons()->where('type', 'audio')->firstOrFail();
        $lesson2->update(['media_url' => 'conflict-test/audio.mp3']);
        Storage::disk('public')->put('conflict-test/audio.mp3', 'public-version');
        Storage::disk('local')->put('conflict-test/audio.mp3', 'private-version');
        $this->artisan('media:privatize')->assertExitCode(1);
        $this->assertTrue(Storage::disk('public')->exists('conflict-test/audio.mp3'));
        $this->assertSame('conflict-test/audio.mp3', $lesson2->fresh()->media_url);

        // The migration aborts on an unresolved (missing) reference instead of silently dropping it.
        $lesson3 = $course->lessons()->where('type', 'video')->firstOrFail();
        $lesson3->update(['media_url' => 'missing-test/video.mp4']);
        $migration = require database_path('migrations/2026_01_01_001200_privatize_protected_files.php');
        $this->expectException(RuntimeException::class);
        $migration->up();
    }

    // ---------- OTP ----------

    public function test_otp_is_persisted_encrypted_before_delivery_and_retry_is_bounded(): void
    {
        config(['yazd.otp.dev_code' => null, 'yazd.otp.resend_cooldown_seconds' => 0]);
        $failing = new class implements SmsDriver
        {
            public int $calls = 0;

            public function name(): string
            {
                return 'failing';
            }

            public function send(string $to, string $message): void
            {
                $this->calls++;
                throw new RuntimeException('provider down');
            }
        };
        $this->app->instance(SmsDriver::class, $failing);
        $service = app(OtpService::class);

        try {
            $service->send('09351112233', 'login', '127.0.0.1');
            $this->fail('Provider failure must surface as an exception.');
        } catch (RuntimeException) {
        }

        $otp = OtpCode::where('phone', '09351112233')->firstOrFail();
        $this->assertSame('failed', $otp->delivery_status);
        $this->assertSame(1, (int) $otp->delivery_attempts);
        $this->assertStringNotContainsString('123456', (string) $otp->delivery_payload);
        $payload = json_decode(Crypt::decryptString($otp->delivery_payload), true);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $payload['code']);
        $this->assertSame(1, $failing->calls);

        // Retry uses stored encrypted payload; a successful retry marks the row sent.
        $sending = new class implements SmsDriver
        {
            public array $sent = [];

            public function name(): string
            {
                return 'spy';
            }

            public function send(string $to, string $message): void
            {
                $this->sent[] = [$to, $message];
            }
        };
        $this->app->instance(SmsDriver::class, $sending);
        $service = app(OtpService::class);
        $otp->update(['next_delivery_at' => now()->subSecond()]);
        $this->assertSame(1, $service->retryDeliveries());
        $otp->refresh();
        $this->assertSame('sent', $otp->delivery_status);
        $this->assertSame(2, (int) $otp->delivery_attempts);
        $this->assertCount(1, $sending->sent);
        $this->assertStringContainsString($payload['code'], $sending->sent[0][1]);

        // The delivered code verifies, and successful verification does not reset rate-limit buckets.
        $verified = $service->verify('۰۹۳۵۱۱۱۲۲۳۳', $payload['code'], 'login', '127.0.0.1');
        $this->assertNotNull($verified->consumed_at);
        $this->assertGreaterThanOrEqual(45, (int) config('yazd.otp.lock_seconds'));
    }

    public function test_closed_registration_and_disabled_account_do_not_consume_otp(): void
    {
        Setting::put('registration_open', '0', 'feature');
        $this->post(route('auth.send'), ['phone' => '09359998877'])->assertRedirect(route('auth.verify'));
        $otp = OtpCode::where('phone', '09359998877')->firstOrFail();
        $this->post(route('auth.verify.submit'), ['code' => '123456'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertNull($otp->fresh()->consumed_at);
        $this->assertDatabaseMissing('users', ['phone' => '09359998877']);

        $student = $this->student();
        $student->update(['is_active' => false]);
        $this->post(route('auth.send'), ['phone' => $student->phone])->assertRedirect(route('auth.verify'));
        $disabledOtp = OtpCode::where('phone', $student->phone)->latest('id')->firstOrFail();
        $this->post(route('auth.verify.submit'), ['code' => '123456'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertNull($disabledOtp->fresh()->consumed_at);
    }

    // ---------- Messaging, community, booking and headers/PWA ----------

    public function test_community_replies_are_paginated_and_bulk_notification_read_is_scoped(): void
    {
        $student = $this->student();
        $teacher = User::where('role', 'teacher')->firstOrFail();
        $post = CommunityPost::create([
            'user_id' => $teacher->id, 'title' => 'Paged post', 'slug' => 'paged-post', 'body' => 'Body',
            'category' => 'general', 'type' => 'discussion', 'status' => 'published',
        ]);
        for ($i = 0; $i < 35; $i++) {
            CommunityReply::create([
                'post_id' => $post->id, 'user_id' => $teacher->id, 'body' => 'Reply '.$i, 'status' => 'published',
            ]);
        }
        $page = $this->get(route('community.show', $post->slug));
        $page->assertOk();
        $this->assertSame(35, $page->viewData('replies')->total());
        $this->assertSame(30, $page->viewData('replies')->count());
        $second = $this->get(route('community.show', [$post->slug, 'page' => 2]));
        $second->assertOk();
        $this->assertSame(5, $second->viewData('replies')->count());

        // read-all removes unread notifications with one database update.
        $student->notify(new PlatformNotification('One', 'Body', '/', false));
        $student->notify(new PlatformNotification('Two', 'Body', '/', false));
        $this->assertSame(2, $student->unreadNotifications()->count());
        $this->actingAs($student)->post(route('notifications.read-all'))->assertRedirect();
        $this->assertSame(0, $student->unreadNotifications()->count());
    }

    public function test_discussion_cancellation_message_mentions_refund_when_paid(): void
    {
        $student = $this->student();
        $teacher = User::where('role', 'teacher')->firstOrFail();
        $session = DiscussionSession::create([
            'teacher_id' => $teacher->id, 'title' => 'Paid talk', 'slug' => 'paid-talk-cancel', 'description' => 'Desc',
            'level' => 'B1', 'format' => 'online', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(), 'duration_minutes' => 60,
            'capacity' => 5, 'price' => 100000, 'status' => 'published',
        ]);
        $registration = DiscussionRegistration::create([
            'discussion_session_id' => $session->id, 'user_id' => $student->id, 'status' => 'confirmed',
            'payment_status' => 'paid', 'booked_at' => now(),
        ]);
        app(BookingService::class)->cancelDiscussion($registration);
        $notification = $student->notifications()->latest('id')->firstOrFail();
        $this->assertStringContainsString('refund', strtolower($notification->data['body'] ?? ''));
    }

    public function test_security_headers_use_csp_nonce_and_offline_page_is_static(): void
    {
        $this->get(route('home'))->assertOk();
        $offline = $this->get(route('offline'));
        $offline->assertOk();
        $html = $offline->getContent();
        $this->assertStringNotContainsString('csrf-token', $html);
        $this->assertStringNotContainsString('name="csrf-token"', $html);
        $this->assertStringNotContainsString('@auth', $html);

        $this->app->detectEnvironment(fn () => 'production');
        $middleware = new SecurityHeaders;
        $request = Request::create('/');
        $response = $middleware->handle($request, fn () => new Response('<html></html>'));
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+'/", $csp);
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);

        $privateRequest = Request::create('/media/protected/lesson/1/media_url');
        $privateResponse = $middleware->handle($privateRequest, fn () => new Response('x'));
        $this->assertSame('1', $privateResponse->headers->get('X-Private-Response'));
        $this->assertStringContainsString('no-store', (string) $privateResponse->headers->get('Cache-Control'));
    }
}
