<?php

namespace Tests\Feature;

use App\Exceptions\OtpException;
use App\Models\Certificate;
use App\Models\CommunityPost;
use App\Models\CommunityReply;
use App\Models\Conversation;
use App\Models\Course;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\LearningResource;
use App\Models\LessonProgress;
use App\Models\Message;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Question;
use App\Models\Report;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use App\Services\CertificateService;
use App\Services\EnrollmentService;
use App\Services\OtpService;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentManager;
use App\Services\Payment\PaymentResult;
use App\Services\PaymentService;
use App\Services\PlacementService;
use App\Services\ProtectedFilePrivatizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductionAuditTest extends TestCase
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

    private function enroll(User $user, Course $course): Enrollment
    {
        return Enrollment::query()->firstOrCreate(
            ['user_id' => $user->id, 'course_id' => $course->id],
            ['source' => 'purchase', 'status' => 'active', 'enrolled_at' => now(), 'cycle_started_at' => now()],
        );
    }

    private function fakeGateway(callable $verify): void
    {
        $this->app->instance(PaymentManager::class, new class($verify) extends PaymentManager
        {
            public function __construct(private $verify) {}

            public function gateway(?string $name = null): PaymentGateway
            {
                $verify = $this->verify;

                return new class($verify) implements PaymentGateway
                {
                    public function __construct(private $verify) {}

                    public function name(): string
                    {
                        return 'test';
                    }

                    public function isConfigured(): bool
                    {
                        return true;
                    }

                    public function initiate(Order $order): array
                    {
                        $authority = 'RACE-'.$order->id.'-'.Str::lower(Str::random(6));

                        return ['redirect_url' => 'https://example.test/pay/'.$authority, 'authority' => $authority];
                    }

                    public function verify(Order $order, array $callback, ?string $expectedAuthority = null): PaymentResult
                    {
                        return ($this->verify)($order, $callback, $expectedAuthority);
                    }
                };
            }
        });
    }

    public function test_cancel_during_verification_keeps_success_evidence_and_marks_reconciliation(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $this->fakeGateway(function (Order $order) {
            app(PaymentService::class)->cancelOrder($order, 'cancelled_during_verify');

            return new PaymentResult(true, 'REF-RACE-'.$order->id, null, ['code' => 100]);
        });

        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course);
        $init = $service->startPayment($order);
        $authority = $init['authority'];

        $result = $service->handleCallback('test', ['Authority' => $authority, 'Status' => 'OK']);
        $payment = Payment::where('authority', $authority)->firstOrFail();

        $this->assertSame('cancelled', $result->order->status);
        $this->assertSame($payment->id, $result->payment->id);
        $this->assertSame('reconciliation_required', $payment->status);
        $this->assertSame('REF-RACE-'.$order->id, $payment->reference_id);
        $this->assertNotNull($payment->verified_at);
        $this->assertSame(0, Enrollment::where('user_id', $this->student->id)->where('course_id', $course->id)->count());

        // Duplicate callback must not create a second alert or payment record.
        $before = $this->admin->notifications()->count();
        $service->handleCallback('test', ['Authority' => $authority, 'Status' => 'OK']);
        $this->assertSame($before, $this->admin->notifications()->count());
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());

        // Customer page presents review state, not an ordinary failure or a new pay button.
        $this->actingAs($this->student)->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee(__('payment.reconciliation_title'))
            ->assertSee('REF-RACE-'.$order->id)
            ->assertDontSee(route('orders.pay', $order), false);
    }

    public function test_success_for_already_cancelled_attempt_is_stored_for_reconciliation(): void
    {
        $course = Course::where('slug', 'c2-mastery')->firstOrFail();
        $this->fakeGateway(fn (Order $order) => new PaymentResult(true, 'REF-LATE-'.$order->id, null, ['code' => 100]));
        $order = Order::create([
            'user_id' => $this->student->id, 'orderable_type' => Course::class, 'orderable_id' => $course->id,
            'description' => 'Legacy cancelled', 'amount' => 1000, 'discount_amount' => 0, 'total_amount' => 1000,
            'status' => 'cancelled', 'expires_at' => now()->addMinutes(10),
        ]);
        $payment = Payment::create([
            'order_id' => $order->id, 'gateway' => 'test', 'authority' => 'LEGACY-CANCELLED', 'amount' => 1000,
            'status' => 'cancelled', 'expires_at' => now()->addMinutes(10),
        ]);

        app(PaymentService::class)->handleCallback('test', ['Authority' => 'LEGACY-CANCELLED', 'Status' => 'OK']);

        $this->assertSame('reconciliation_required', $payment->fresh()->status);
        $this->assertSame('REF-LATE-'.$order->id, $payment->fresh()->reference_id);
        $this->assertSame(0, Enrollment::query()->count());
        $this->assertGreaterThan(0, $this->admin->notifications()->count());
    }

    public function test_protected_file_cleanup_verifies_sha256_and_removes_only_verified_public_copy(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $paid = LearningResource::create([
            'title' => 'Cleanup paid', 'slug' => 'cleanup-paid', 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'paid/cleanup.pdf', 'is_free' => false, 'is_published' => true,
        ]);
        Storage::disk('public')->put('paid/cleanup.pdf', 'paid-content');

        $report = app(ProtectedFilePrivatizer::class)->run();
        $this->assertTrue(Storage::disk('local')->exists('paid/cleanup.pdf'));
        $this->assertSame('paid-content', Storage::disk('local')->get('paid/cleanup.pdf'));
        $this->assertFalse(Storage::disk('public')->exists('paid/cleanup.pdf'));
        $this->assertSame('paid/cleanup.pdf', $paid->fresh()->file_path);
        $this->assertGreaterThanOrEqual(1, $report['removed_public']);

        // Conflicting private copy: public original must stay for manual review.
        LearningResource::create([
            'title' => 'Conflict paid', 'slug' => 'conflict-paid', 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'paid/conflict.pdf', 'is_free' => false, 'is_published' => true,
        ]);
        Storage::disk('public')->put('paid/conflict.pdf', 'public-version');
        Storage::disk('local')->put('paid/conflict.pdf', 'different-private-version');
        $second = app(ProtectedFilePrivatizer::class)->run();
        $this->assertTrue(Storage::disk('public')->exists('paid/conflict.pdf'));
        $this->assertGreaterThanOrEqual(1, $second['conflict']);

        // Repeat pass is safe.
        app(ProtectedFilePrivatizer::class)->run();
        $this->assertTrue(Storage::disk('local')->exists('paid/cleanup.pdf'));
    }

    public function test_exercise_get_never_starts_attempt_and_expired_attempt_needs_explicit_post(): void
    {
        $exercise = Exercise::create([
            'title' => 'Refresh guard', 'slug' => 'refresh-guard', 'type' => 'grammar', 'level' => 'B1',
            'difficulty' => 'easy', 'time_limit_minutes' => 1, 'randomized' => true, 'is_published' => true,
        ]);
        Question::create(['exercise_id' => $exercise->id, 'type' => 'fill_blank', 'question' => 'I ___ here.', 'correct_answer' => 'am', 'points' => 1]);

        $this->actingAs($this->student)->get(route('exercises.show', $exercise->slug))->assertOk();
        $this->assertSame(0, ExerciseAttempt::where('exercise_id', $exercise->id)->count());

        $this->actingAs($this->student)->post(route('exercises.start', $exercise->slug))->assertRedirect(route('exercises.show', $exercise->slug));
        $first = ExerciseAttempt::where('exercise_id', $exercise->id)->where('user_id', $this->student->id)->firstOrFail();
        $this->assertSame('in_progress', $first->status);

        $this->actingAs($this->student)->get(route('exercises.show', $exercise->slug))->assertOk();
        $this->assertSame(1, ExerciseAttempt::where('exercise_id', $exercise->id)->count());

        $this->travel(2)->minutes();
        $this->actingAs($this->student)->get(route('exercises.show', $exercise->slug))->assertOk();
        $this->assertSame('expired', $first->fresh()->status);
        $this->assertSame(1, ExerciseAttempt::where('exercise_id', $exercise->id)->count());

        $this->actingAs($this->student)->post(route('exercises.start', $exercise->slug))->assertRedirect();
        $this->assertSame(2, ExerciseAttempt::where('exercise_id', $exercise->id)->count());

        $other = User::factory()->create();
        $fresh = ExerciseAttempt::where('user_id', $this->student->id)->latest('id')->firstOrFail();
        $this->actingAs($other)->get(route('exercises.result', $fresh))->assertForbidden();
    }

    public function test_archived_course_keeps_existing_student_access_and_blocks_new_buyers(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $lesson = $course->lessons()->firstOrFail();
        $this->enroll($this->student, $course);
        $course->update(['status' => 'archived']);

        $this->actingAs($this->student)->get(route('learn.course', $course->slug))->assertOk();
        $this->actingAs($this->student)->get(route('learn.lesson', [$course->slug, $lesson->id]))->assertOk();
        $this->actingAs($this->student)->get(route('courses.show', $course->slug))->assertOk();
        auth()->logout();
        $this->get(route('courses.show', $course->slug))->assertNotFound();

        $newUser = User::factory()->create();
        $this->actingAs($newUser)->post(route('courses.enroll', $course->slug))->assertNotFound();
        $this->assertSame(0, Order::where('user_id', $newUser->id)->where('orderable_id', $course->id)->count());
    }

    public function test_repurchase_preserves_progress_and_attempts_and_starts_new_cycle(): void
    {
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $lesson = $course->lessons()->firstOrFail();
        $exercise = Exercise::where('course_id', $course->id)->firstOrFail();
        $enrollment = Enrollment::create([
            'user_id' => $this->student->id, 'course_id' => $course->id, 'source' => 'purchase', 'status' => 'active',
            'enrolled_at' => now()->subDays(2), 'cycle_started_at' => now()->subDays(2), 'completed_at' => now()->subDay(),
        ]);
        LessonProgress::create([
            'user_id' => $this->student->id, 'lesson_id' => $lesson->id, 'course_id' => $course->id,
            'watched_seconds' => 10, 'last_position_seconds' => 10, 'completed_at' => now()->subDay(),
        ]);
        ExerciseAttempt::create([
            'exercise_id' => $exercise->id, 'user_id' => $this->student->id, 'status' => 'graded',
            'score' => 5, 'max_score' => 5, 'submitted_at' => now()->subDay(), 'graded_at' => now()->subDay(),
        ]);

        $service = app(EnrollmentService::class);
        $service->revoke($this->student, $course);
        $this->assertSame('revoked', $enrollment->fresh()->status);

        $new = $service->enroll($this->student, $course, 'purchase');
        $this->assertSame('active', $new->status);
        $this->assertNull($new->completed_at);
        $this->assertTrue($new->cycle_started_at->gt(now()->subMinute()));
        $this->assertDatabaseHas('lesson_progress', ['user_id' => $this->student->id, 'lesson_id' => $lesson->id]);
        $this->assertDatabaseHas('exercise_attempts', ['user_id' => $this->student->id, 'exercise_id' => $exercise->id]);
        $this->assertSame(0, $service->progressSummary($this->student, $course)['completed']);
    }

    public function test_certificate_history_is_preserved_and_revoked_code_never_becomes_valid(): void
    {
        $course = Course::where('slug', 'c2-mastery')->firstOrFail();
        $course->update(['certificate_enabled' => true]);
        $enrollment = $this->enroll($this->student, $course);
        $cycle = app(EnrollmentService::class)->activeCycle($this->student, $course);
        foreach ($course->lessons()->pluck('id') as $lessonId) {
            LessonProgress::create([
                'user_id' => $this->student->id, 'lesson_id' => $lessonId, 'course_id' => $course->id,
                'cycle_id' => $cycle->id, 'watched_seconds' => 10, 'completed_at' => now(),
            ]);
        }
        $cycle->update(['status' => 'completed', 'completed_at' => now()]);
        $enrollment->update(['completed_at' => now()]);
        $service = app(CertificateService::class);

        $first = $service->issueIfEligible($this->student, $course);
        $this->assertNotNull($first);
        $oldCode = $first->code;

        $this->actingAs($this->admin)->post(route('admin.certificates.revoke', $first), ['reason' => 'Test revoke'])->assertRedirect();
        $this->assertNotNull($first->fresh()->revoked_at);
        $this->assertNull($service->findValid($oldCode));

        $this->actingAs($this->admin)->post(route('admin.certificates.restore', $first))->assertSessionHasErrors('certificate');
        $this->assertNotNull($first->fresh()->revoked_at);

        // A revoked certificate is not reissued in the same completed cycle.
        $this->assertNull($service->issueIfEligible($this->student, $course));

        // Reactivation starts a new cycle with fresh progress; the old revoked row stays intact.
        $enrollments = app(EnrollmentService::class);
        $enrollments->revoke($this->student, $course);
        $enrollment = $enrollments->enroll($this->student, $course, 'purchase');
        $cycle = $enrollments->activeCycle($this->student, $course);
        foreach ($course->lessons()->pluck('id') as $lessonId) {
            LessonProgress::create([
                'user_id' => $this->student->id, 'lesson_id' => $lessonId, 'course_id' => $course->id,
                'cycle_id' => $cycle->id, 'watched_seconds' => 10, 'completed_at' => now(),
            ]);
        }
        $cycle->update(['status' => 'completed', 'completed_at' => now()]);
        $enrollment->update(['completed_at' => now()]);
        $second = $service->issueIfEligible($this->student, $course);
        $this->assertNotNull($second);
        $this->assertNotSame($first->id, $second->id);
        $this->assertNotSame($oldCode, $second->code);
        $this->assertSame(2, Certificate::where('user_id', $this->student->id)->where('course_id', $course->id)->count());
        $this->assertTrue($first->fresh()->revoked_at !== null);
        $this->assertNull($service->findValid($oldCode));
        $this->assertNotNull($service->findValid($second->code));
    }

    public function test_standalone_writing_submission_is_visible_and_gradable_only_by_owner_teacher(): void
    {
        $exercise = Exercise::create([
            'title' => 'Standalone writing', 'slug' => 'standalone-writing', 'type' => 'writing', 'level' => 'B1',
            'difficulty' => 'easy', 'created_by' => $this->teacher->id, 'is_published' => true,
        ]);
        $this->actingAs($this->student)->post(route('submissions.store'), [
            'type' => 'writing', 'exercise_id' => $exercise->id, 'text_content' => 'My standalone essay.',
        ])->assertRedirect();
        $submission = Submission::firstOrFail();
        $this->assertNull($submission->course_id);

        $otherTeacher = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($this->teacher)->get(route('teacher.submissions'))->assertOk()->assertSee($this->student->name);
        $this->actingAs($this->teacher)->get(route('teacher.submission', $submission))->assertOk();
        $this->actingAs($otherTeacher)->get(route('teacher.submission', $submission))->assertForbidden();
        $this->actingAs($otherTeacher)->post(route('teacher.submission.grade', $submission), ['score' => 10, 'feedback' => 'No'])->assertForbidden();

        $this->actingAs($this->teacher)->post(route('teacher.submission.grade', $submission), ['score' => 80, 'feedback' => 'Good'])->assertSessionHasNoErrors();
        $this->actingAs($this->teacher)->post(route('teacher.submission.grade', $submission), ['score' => 90, 'feedback' => 'Better'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('submission_grade_history', ['submission_id' => $submission->id, 'score' => 80, 'feedback' => 'Good']);
        $this->assertSame(90, (int) $submission->fresh()->score);
        $this->actingAs($this->admin)->get(route('teacher.submission', $submission))->assertOk();

        // Audio privacy follows the same authorization.
        $this->actingAs($otherTeacher)->get(route('submissions.audio', $submission))->assertForbidden();
        $this->actingAs($this->student)->get(route('submissions.show', $submission))->assertOk();
    }

    public function test_teacher_and_category_validation_rejects_wrong_roles_and_types(): void
    {
        $start = now('Asia/Tehran')->addDays(7)->setTime(10, 0);
        $slotPayload = [
            'teacher_id' => $this->student->id, 'title' => 'Bad teacher', 'type' => 'group', 'format' => 'online',
            'starts_at' => $start->format('Y-m-d\TH:i'), 'ends_at' => $start->copy()->addHour()->format('Y-m-d\TH:i'),
            'capacity' => 2, 'price' => 0, 'is_published' => '1',
        ];
        $this->actingAs($this->admin)->post(route('admin.class-slots.store'), $slotPayload)->assertSessionHasErrors('teacher_id');

        $blogCategory = DB::table('categories')->where('type', 'blog')->value('id');
        $this->actingAs($this->admin)->post(route('admin.resources.store'), [
            'title' => 'Wrong category', 'type' => 'pdf', 'category_id' => $blogCategory, 'is_published' => '1',
        ])->assertSessionHasErrors('category_id');

        $courseCategory = DB::table('categories')->where('type', 'course')->value('id');
        $this->actingAs($this->admin)->post(route('admin.resources.store'), [
            'title' => 'Right category', 'type' => 'pdf', 'category_id' => $courseCategory, 'is_published' => '1',
        ])->assertSessionHasErrors('category_id');

        $this->actingAs($this->admin)->post(route('admin.courses.store'), [
            'title' => 'Bad teacher course', 'description' => 'Desc', 'level' => 'B1', 'teacher_id' => $this->student->id,
            'price' => 0, 'status' => 'draft', 'completion_min_watch_percent' => 80,
        ])->assertSessionHasErrors('teacher_id');
    }

    public function test_follow_up_exercise_must_be_owned_published_and_level_matched(): void
    {
        $otherTeacher = User::factory()->create(['role' => 'teacher']);
        $session = DiscussionSession::create([
            'title' => 'Follow up session', 'slug' => 'follow-up-session', 'description' => 'Desc', 'level' => 'B1',
            'teacher_id' => $this->teacher->id, 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(),
            'format' => 'online', 'capacity' => 3, 'price' => 0, 'status' => 'open', 'is_published' => true,
        ]);
        DiscussionRegistration::create([
            'discussion_session_id' => $session->id, 'user_id' => $this->student->id, 'status' => 'confirmed',
            'payment_status' => 'not_required', 'booked_at' => now(),
        ]);
        $otherExercise = Exercise::create([
            'title' => 'Other teacher exercise', 'slug' => 'other-teacher-exercise', 'type' => 'grammar', 'level' => 'B1',
            'difficulty' => 'easy', 'created_by' => $otherTeacher->id, 'is_published' => true,
        ]);
        $wrongLevel = Exercise::create([
            'title' => 'Wrong level exercise', 'slug' => 'wrong-level-exercise', 'type' => 'grammar', 'level' => 'C1',
            'difficulty' => 'easy', 'created_by' => $this->teacher->id, 'is_published' => true,
        ]);
        $good = Exercise::create([
            'title' => 'Good follow up', 'slug' => 'good-follow-up', 'type' => 'grammar', 'level' => 'B1',
            'difficulty' => 'easy', 'created_by' => $this->teacher->id, 'is_published' => true,
        ]);

        $this->actingAs($this->teacher)->post(route('teacher.session.record', $session), [
            'user_id' => $this->student->id, 'attendance' => 'present', 'follow_up_exercise_id' => $otherExercise->id,
        ])->assertSessionHasErrors('follow_up_exercise_id');
        $this->actingAs($this->teacher)->post(route('teacher.session.record', $session), [
            'user_id' => $this->student->id, 'attendance' => 'present', 'follow_up_exercise_id' => $wrongLevel->id,
        ])->assertSessionHasErrors('follow_up_exercise_id');
        $this->actingAs($this->teacher)->post(route('teacher.session.record', $session), [
            'user_id' => $this->student->id, 'attendance' => 'present', 'follow_up_exercise_id' => $good->id,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('session_records', ['discussion_session_id' => $session->id, 'follow_up_exercise_id' => $good->id]);
    }

    public function test_placement_requires_complete_increasing_levels(): void
    {
        $defaults = config('yazd.public_defaults');
        $payload = [];
        foreach ($defaults as $key => $value) {
            $payload[$key] = $value;
        }
        $payload['placement_boundaries'] = json_encode(['A1' => 0, 'A2' => 10, 'B1' => 30, 'B2' => 50, 'C1' => 70]);
        $this->actingAs($this->admin)->put(route('admin.settings.update'), $payload)->assertSessionHasErrors('placement_boundaries');

        $payload['placement_boundaries'] = json_encode(['A1' => 0, 'A2' => 20, 'B1' => 10, 'B2' => 50, 'C1' => 70, 'C2' => 85]);
        $this->actingAs($this->admin)->put(route('admin.settings.update'), $payload)->assertSessionHasErrors('placement_boundaries');

        $payload['placement_boundaries'] = json_encode(['A1' => 0, 'A2' => 10, 'B1' => 30, 'B2' => 50, 'C1' => 70, 'C2' => 85]);
        $this->actingAs($this->admin)->put(route('admin.settings.update'), $payload)->assertSessionHasNoErrors();
        $service = app(PlacementService::class);
        $this->assertSame('A1', $service->levelFor(0));
        $this->assertSame('B2', $service->levelFor(50));
        $this->assertSame('C2', $service->levelFor(100));
    }

    public function test_community_reply_counters_parent_validation_and_report_open_key(): void
    {
        Setting::put('community_require_approval', '0', 'feature');
        $post = CommunityPost::create([
            'user_id' => $this->teacher->id, 'category' => 'grammar', 'title' => 'Counter topic', 'slug' => 'counter-topic',
            'body' => 'Body', 'type' => 'discussion', 'status' => 'published',
        ]);
        $this->actingAs($this->student)->post(route('community.reply', $post->slug), ['body' => 'First reply'])->assertRedirect();
        $reply = CommunityReply::firstOrFail();
        $this->assertSame(1, $post->fresh()->replies_count);

        $otherPost = CommunityPost::create([
            'user_id' => $this->teacher->id, 'category' => 'grammar', 'title' => 'Other topic', 'slug' => 'other-topic',
            'body' => 'Body', 'type' => 'discussion', 'status' => 'published',
        ]);
        $this->actingAs($this->student)->post(route('community.reply', $otherPost->slug), ['body' => 'Bad parent', 'parent_id' => $reply->id])
            ->assertSessionHasErrors('parent_id');
        $this->actingAs($this->student)->post(route('community.reply', $post->slug), ['body' => 'Bad missing parent', 'parent_id' => 999999])
            ->assertSessionHasErrors('parent_id');

        $this->actingAs($this->admin)->post(route('admin.moderation.replies.update', $reply), ['status' => 'hidden'])->assertRedirect();
        $this->assertSame(0, $post->fresh()->replies_count);
        $this->actingAs($this->admin)->post(route('admin.moderation.replies.update', $reply), ['status' => 'published'])->assertRedirect();
        $this->assertSame(1, $post->fresh()->replies_count);

        $this->actingAs($this->student)->post(route('report.store'), [
            'reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'Spam',
        ])->assertRedirect();
        $report = Report::firstOrFail();
        $this->assertNotNull($report->open_key);
        $this->actingAs($this->student)->post(route('report.store'), [
            'reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'Spam again',
        ])->assertRedirect();
        $this->assertSame(1, Report::count());

        $this->actingAs($this->admin)->post(route('admin.moderation.reports.update', $report), ['status' => 'resolved'])->assertRedirect();
        $this->assertNull($report->fresh()->open_key);
        $this->actingAs($this->student)->post(route('report.store'), [
            'reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'New issue',
        ])->assertRedirect();
        $this->assertSame(2, Report::count());
    }

    public function test_message_inbox_is_paginated_and_notifies_limited_teacher_access(): void
    {
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $this->enroll($this->student, $course);
        $conversation = Conversation::create(['student_id' => $this->student->id, 'teacher_id' => $this->teacher->id, 'subject' => 'Hello']);
        for ($i = 1; $i <= 35; $i++) {
            Message::create(['conversation_id' => $conversation->id, 'sender_id' => $this->student->id, 'body' => 'Message '.$i]);
        }

        $index = $this->actingAs($this->teacher)->get(route('messages.index'));
        $index->assertOk();
        $this->assertSame(1, $index->viewData('conversations')->count());
        $this->assertSame(35, $index->viewData('conversations')->first()->unread_count);

        // Opening a conversation defaults to the newest page (page 2, messages 31-35).
        $show = $this->actingAs($this->teacher)->get(route('messages.show', $conversation));
        $show->assertOk();
        $this->assertSame(5, $show->viewData('messages')->count());
        $this->assertSame(35, $show->viewData('messages')->total());
        $this->assertTrue($show->viewData('messages')->hasPages());
        $this->assertSame(2, $show->viewData('messages')->currentPage());
        // Only the 5 messages on the visible newest page are marked read.
        $this->assertSame(30, Message::where('conversation_id', $conversation->id)->whereNull('read_at')->count());
        $pageOne = $this->actingAs($this->teacher)->get(route('messages.show', ['conversation' => $conversation, 'page' => 1]));
        $pageOne->assertOk();
        $this->assertSame(30, $pageOne->viewData('messages')->count());
        $this->assertSame(0, Message::where('conversation_id', $conversation->id)->whereNull('read_at')->count());

        // Demoted/inactive teacher cannot receive new messages in this conversation.
        $this->teacher->update(['role' => 'student']);
        $this->actingAs($this->student)->post(route('messages.store', $conversation), ['body' => 'Blocked'])->assertForbidden();
        $this->assertDatabaseMissing('messages', ['body' => 'Blocked']);
    }

    public function test_notification_read_redirect_rejects_external_urls(): void
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id, 'type' => 'App\\Notifications\\PlatformNotification', 'notifiable_type' => User::class,
            'notifiable_id' => $this->student->id, 'data' => json_encode(['title' => 'Hi', 'body' => 'Body', 'url' => 'https://evil.example/phish']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->student)->post(route('notifications.read', $id))->assertRedirect(route('notifications.index'));

        $localId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $localId, 'type' => 'App\\Notifications\\PlatformNotification', 'notifiable_type' => User::class,
            'notifiable_id' => $this->student->id, 'data' => json_encode(['title' => 'Hi', 'body' => 'Body', 'url' => '/dashboard']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->student)->post(route('notifications.read', $localId))->assertRedirect('/dashboard');
        $other = User::factory()->create();
        $this->actingAs($other)->post(route('notifications.read', $localId))->assertNotFound();
        $this->actingAs($this->student)->get(route('notifications.read', $localId))->assertStatus(405);
    }

    public function test_otp_normalizes_arabic_digits_and_phone_change_verify_uses_ip_limit(): void
    {
        $otp = app(OtpService::class);
        $this->assertSame('09121234567', $otp->normalizePhone('٠٩١٢١٢٣٤٥٦٧'));
        $this->assertSame('09121234567', $otp->normalizePhone('۰۹۱۲۱۲۳۴۵۶۷'));
        $this->assertSame('09121234567', $otp->normalizePhone('+98 912 123 4567'));
        $this->assertTrue($otp->isValidPhone($otp->normalizePhone('۰۹۱۲۱۲۳۴۵۶۷')));

        config(['yazd.otp.verify_attempts_ip_per_minute' => 1]);
        $otp->send('09121234567', 'change_phone', '203.0.113.9');
        try {
            $otp->verify('09121234567', '000000', 'change_phone', '203.0.113.9');
            $this->fail('Wrong OTP should fail.');
        } catch (OtpException $e) {
            $this->assertStringNotContainsString('too many', strtolower($e->getMessage()));
        }
        try {
            // Second verification from the same IP is limited even with the correct code.
            $otp->verify('09121234567', '123456', 'change_phone', '203.0.113.9');
            $this->fail('IP verification limit should block the second attempt.');
        } catch (OtpException $e) {
            $this->assertSame(429, $e->status);
        }
    }
}
