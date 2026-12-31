<?php

namespace Tests\Feature;

use App\Exceptions\PaymentException;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentCycle;
use App\Models\Exercise;
use App\Models\LearningResource;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\MediaAsset;
use App\Models\Question;
use App\Models\Refund;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\ExerciseService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeepRemediationTest extends TestCase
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

    private function course(array $overrides = []): Course
    {
        return Course::create($overrides + [
            'teacher_id' => $this->teacher->id,
            'created_by' => $this->admin->id,
            'title' => 'Deep Course', 'slug' => 'deep-course-'.uniqid(),
            'description' => 'Course', 'level' => 'B1', 'price' => 0,
            'status' => 'published', 'completion_min_watch_percent' => 80,
            'completion_require_exercises' => true, 'certificate_enabled' => true,
        ]);
    }

    private function lesson(Course $course): Lesson
    {
        return Lesson::create([
            'course_id' => $course->id, 'title' => 'Lesson', 'slug' => 'lesson-'.uniqid(),
            'type' => 'text', 'content' => 'Read this', 'duration_minutes' => 1,
            'position' => 1, 'is_free_preview' => false,
        ]);
    }

    public function test_production_seeding_preserves_custom_settings_and_is_idempotent(): void
    {
        Setting::put('registration_open', '0');
        Setting::query()->where('key', 'booking_waitlist_enabled')->delete();
        Cache::flush();
        $usersBefore = User::count();
        $oldEnv = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            Artisan::call('db:seed', ['--force' => true]);
            Artisan::call('db:seed', ['--force' => true]);
        } finally {
            $this->app['env'] = $oldEnv;
        }

        $this->assertSame('0', Setting::get('registration_open'));
        $this->assertNotNull(Setting::get('booking_waitlist_enabled'));
        $this->assertSame($usersBefore, User::count());
        $this->assertSame(3, User::whereIn('phone', ['09120000000', '09120000001', '09120000002'])->count());
        $this->assertSame(1, Course::where('slug', 'b1-foundation')->count());
    }

    public function test_exercise_update_increments_version_preserves_creator_and_move_updates_both(): void
    {
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();
        $originalCreator = (int) $exercise->created_by;
        $originalVersion = (int) ($exercise->content_version ?: 1);

        $this->actingAs($this->admin)->put(route('admin.exercises.update', $exercise), [
            'title' => 'Updated title', 'course_id' => $exercise->course_id, 'lesson_id' => $exercise->lesson_id,
            'type' => $exercise->type, 'level' => $exercise->level, 'difficulty' => $exercise->difficulty,
            'instructions' => $exercise->instructions, 'is_published' => 1,
        ])->assertSessionHasNoErrors();

        $exercise->refresh();
        $this->assertSame($originalCreator, (int) $exercise->created_by);
        $this->assertSame($originalVersion + 1, (int) $exercise->content_version);

        $target = Exercise::create([
            'title' => 'Target', 'slug' => 'target-'.uniqid(), 'type' => 'grammar', 'level' => 'B1',
            'difficulty' => 'easy', 'is_published' => false, 'created_by' => $this->teacher->id,
        ]);
        $source = Exercise::create([
            'title' => 'Source', 'slug' => 'source-'.uniqid(), 'type' => 'grammar', 'level' => 'B1',
            'difficulty' => 'easy', 'is_published' => false, 'created_by' => $this->teacher->id,
        ]);
        $question = Question::create([
            'exercise_id' => $source->id, 'type' => 'true_false', 'question' => 'Move me',
            'options' => ['True', 'False'], 'correct_answer' => 'true', 'points' => 1, 'position' => 1,
        ]);
        $sourceVersion = (int) ($source->content_version ?: 1);
        $targetVersion = (int) ($target->content_version ?: 1);

        $this->actingAs($this->admin)->put(route('admin.questions.update', $question), [
            'exercise_id' => $target->id, 'type' => 'true_false', 'question' => 'Move me',
            'correct_answer' => 'true', 'points' => 1, 'position' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame($sourceVersion + 1, (int) $source->fresh()->content_version);
        $this->assertSame($targetVersion + 1, (int) $target->fresh()->content_version);
    }

    public function test_required_exercise_in_active_cycle_cannot_be_unpublished_deleted_or_moved(): void
    {
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();
        app(EnrollmentService::class)->enroll($this->student, $course);
        $cycle = EnrollmentCycle::where('user_id', $this->student->id)->where('course_id', $course->id)->firstOrFail();
        $this->assertContains((int) $exercise->id, $cycle->requiredExerciseIds());

        $payload = [
            'title' => $exercise->title, 'course_id' => $exercise->course_id, 'lesson_id' => $exercise->lesson_id,
            'type' => $exercise->type, 'level' => $exercise->level, 'difficulty' => $exercise->difficulty,
            'is_published' => 0,
        ];
        $this->actingAs($this->admin)->put(route('admin.exercises.update', $exercise), $payload)
            ->assertSessionHasErrors('record');
        $this->assertTrue($exercise->fresh()->is_published);

        $this->actingAs($this->admin)->delete(route('admin.exercises.destroy', $exercise))
            ->assertSessionHasErrors('record');
        $this->assertDatabaseHas('exercises', ['id' => $exercise->id]);

        $other = Exercise::create([
            'title' => 'Other course exercise', 'slug' => 'other-'.uniqid(), 'type' => 'grammar', 'level' => 'B1',
            'difficulty' => 'easy', 'is_published' => true,
        ]);
        $payload['is_published'] = 1;
        $payload['course_id'] = null;
        $payload['lesson_id'] = null;
        $this->actingAs($this->admin)->put(route('admin.exercises.update', $exercise), $payload)
            ->assertSessionHasErrors('record');
        $this->assertSame((int) $course->id, (int) $exercise->fresh()->course_id);
    }

    public function test_productive_submission_prompt_snapshot_and_completion_regrade_flow(): void
    {
        $course = $this->course();
        $lesson = $this->lesson($course);
        $exercise = Exercise::create([
            'course_id' => $course->id, 'created_by' => $this->teacher->id,
            'title' => 'Write task', 'slug' => 'write-'.uniqid(), 'type' => 'writing', 'level' => 'B1',
            'difficulty' => 'easy', 'instructions' => 'Write carefully', 'passage' => 'Describe your city.',
            'is_published' => true,
        ]);
        Question::create([
            'exercise_id' => $exercise->id, 'type' => 'essay', 'question' => 'Original exact prompt',
            'points' => 10, 'position' => 1,
        ]);
        $enroll = app(EnrollmentService::class)->enroll($this->student, $course);
        $cycle = app(EnrollmentService::class)->activeCycle($this->student, $course);
        app(EnrollmentService::class)->recordProgress($this->student, $course, $lesson, 0, 0, true);
        $this->assertFalse(app(EnrollmentService::class)->meetsCompletionRules($this->student, $course));

        $this->actingAs($this->student)->post(route('submissions.store'), [
            'type' => 'writing', 'exercise_id' => $exercise->id, 'text_content' => 'My city is Yazd.',
        ])->assertRedirect();
        $submission = Submission::firstOrFail();
        $this->assertSame((int) $cycle->id, (int) $submission->cycle_id);
        $this->assertSame('Describe your city.', $submission->prompt);
        $this->assertSame((int) $exercise->id, (int) $submission->exercise_id);

        // The page shown to the student and teacher uses the frozen prompt.
        $exercise->update(['passage' => 'Changed later prompt.', 'content_version' => 2]);
        $this->actingAs($this->student)->get(route('submissions.show', $submission))
            ->assertOk()->assertSee('Describe your city.')->assertDontSee('Changed later prompt.');
        $this->actingAs($this->teacher)->get(route('teacher.submission', $submission))
            ->assertOk()->assertSee('Describe your city.')->assertDontSee('Changed later prompt.');

        // Pending does not complete the course.
        $this->assertNull($enroll->fresh()->completed_at);

        $this->actingAs($this->teacher)->post(route('teacher.submission.grade', $submission), ['score' => 55, 'feedback' => 'Not yet']);
        $this->assertNull($enroll->fresh()->completed_at);

        $this->actingAs($this->teacher)->post(route('teacher.submission.grade', $submission), ['score' => 80, 'feedback' => 'Pass']);
        $this->assertNotNull($enroll->fresh()->completed_at);
        $this->assertSame(1, Certificate::where('user_id', $this->student->id)->where('course_id', $course->id)->count());

        // Regrading pass -> fail recalculates completion and revokes the certificate.
        $this->actingAs($this->teacher)->post(route('teacher.submission.grade', $submission), ['score' => 40, 'feedback' => 'Fail']);
        $this->assertNull($enroll->fresh()->completed_at);
        $this->assertNotNull(Certificate::where('user_id', $this->student->id)->where('cycle_id', $cycle->id)->firstOrFail()->revoked_at);
        $this->assertSame(2, \DB::table('submission_grade_history')->where('submission_id', $submission->id)->count());

        // Fail -> pass restores completion. The revoked code remains revoked for this cycle.
        $this->actingAs($this->teacher)->post(route('teacher.submission.grade', $submission), ['score' => 95, 'feedback' => 'Pass again']);
        $this->assertNotNull($enroll->fresh()->completed_at);
        $this->assertNotNull(Certificate::where('user_id', $this->student->id)->where('cycle_id', $cycle->id)->firstOrFail()->revoked_at);
        $this->assertSame(1, Certificate::where('user_id', $this->student->id)->where('course_id', $course->id)->count());
    }

    public function test_old_cycle_submission_cannot_satisfy_new_cycle(): void
    {
        $course = $this->course();
        $lesson = $this->lesson($course);
        $exercise = Exercise::create([
            'course_id' => $course->id, 'created_by' => $this->teacher->id,
            'title' => 'Write task', 'slug' => 'write-'.uniqid(), 'type' => 'writing', 'level' => 'B1',
            'difficulty' => 'easy', 'passage' => 'Prompt', 'is_published' => true,
        ]);
        $enrollment = app(EnrollmentService::class)->enroll($this->student, $course);
        $oldCycle = app(EnrollmentService::class)->activeCycle($this->student, $course);
        Submission::create([
            'user_id' => $this->student->id, 'exercise_id' => $exercise->id, 'course_id' => $course->id,
            'cycle_id' => $oldCycle->id, 'type' => 'writing', 'prompt' => 'Prompt',
            'text_content' => 'Answer', 'status' => 'graded', 'score' => 90,
        ]);
        $newCycle = EnrollmentCycle::create([
            'enrollment_id' => $enrollment->id, 'user_id' => $this->student->id, 'course_id' => $course->id,
            'source' => 'free', 'status' => 'active', 'started_at' => now(),
            'curriculum_version' => 'new', 'required_lesson_ids' => [$lesson->id],
            'required_exercise_ids' => [$exercise->id], 'completion_policy' => [
                'completion_min_watch_percent' => 80, 'completion_require_exercises' => true,
                'certificate_enabled' => true, 'lesson_durations' => [(string) $lesson->id => 60],
            ], 'completion_min_watch_percent' => 80, 'completion_require_exercises' => true,
        ]);
        $enrollment->update(['current_cycle_id' => $newCycle->id]);
        LessonProgress::create([
            'user_id' => $this->student->id, 'lesson_id' => $lesson->id, 'course_id' => $course->id,
            'cycle_id' => $newCycle->id, 'watched_seconds' => 0, 'last_position_seconds' => 0,
            'completed_at' => now(),
        ]);

        $this->assertFalse(app(EnrollmentService::class)->meetsCompletionRules($this->student, $course));
    }

    public function test_teacher_grading_view_uses_attempt_question_snapshot_after_edit(): void
    {
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $exercise = Exercise::create([
            'course_id' => $course->id, 'created_by' => $this->teacher->id,
            'title' => 'Manual task', 'slug' => 'manual-'.uniqid(), 'type' => 'writing', 'level' => 'B1',
            'difficulty' => 'easy', 'is_published' => true,
        ]);
        $question = Question::create([
            'exercise_id' => $exercise->id, 'type' => 'essay', 'question' => 'Original question text',
            'points' => 5, 'position' => 1,
        ]);
        app(EnrollmentService::class)->enroll($this->student, $course);
        $attempt = app(ExerciseService::class)->startAttempt($this->student, $exercise);
        app(ExerciseService::class)->submit($this->student, $exercise, [$question->id => 'My original answer'], $attempt->id);

        $question->update(['question' => 'Changed current question text']);

        $this->actingAs($this->teacher)->get(route('teacher.exercise-attempts.index'))
            ->assertOk()->assertSee('Original question text')->assertDontSee('Changed current question text');
    }

    public function test_certificate_issuance_uses_frozen_cycle_policy(): void
    {
        $course = $this->course(['certificate_enabled' => true]);
        $lesson = $this->lesson($course);
        app(EnrollmentService::class)->enroll($this->student, $course);
        $cycle = app(EnrollmentService::class)->activeCycle($this->student, $course);

        // Administrator disables certificates after the cycle started. The cycle keeps its policy.
        $course->update(['certificate_enabled' => false]);
        app(EnrollmentService::class)->recordProgress($this->student, $course, $lesson, 0, 0, true);
        $this->assertTrue((bool) $cycle->fresh()->completion_policy['certificate_enabled']);
        $this->assertSame(1, Certificate::where('user_id', $this->student->id)->where('course_id', $course->id)->count());

        // Inverse: disabled at cycle start then enabled later must not issue in that cycle.
        $student2 = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $courseDisabled = $this->course(['certificate_enabled' => false]);
        $lesson2 = $this->lesson($courseDisabled);
        app(EnrollmentService::class)->enroll($student2, $courseDisabled);
        $courseDisabled->update(['certificate_enabled' => true]);
        app(EnrollmentService::class)->recordProgress($student2, $courseDisabled, $lesson2, 0, 0, true);
        $this->assertSame(0, Certificate::where('user_id', $student2->id)->where('course_id', $courseDisabled->id)->count());

        // Disabling live setting does not stop the existing eligibility window.
        $this->artisan('certificates:reconcile')->assertExitCode(0);
    }

    public function test_public_media_is_privatized_when_resource_becomes_paid_and_failures_abort(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $resource = LearningResource::create([
            'title' => 'Free guide', 'slug' => 'free-guide-'.uniqid(), 'type' => 'pdf',
            'course_id' => $course->id, 'file_path' => 'paid-transition/guide.pdf',
            'is_free' => true, 'is_published' => true,
        ]);
        Storage::disk('public')->put('paid-transition/guide.pdf', 'guide-content');
        $asset = MediaAsset::create([
            'user_id' => $this->admin->id, 'disk' => 'public', 'path' => 'paid-transition/guide.pdf',
            'original_name' => 'guide.pdf', 'filename' => 'guide.pdf', 'mime_type' => 'application/pdf', 'size' => 13,
        ]);

        $this->actingAs($this->admin)->put(route('admin.resources.update', $resource), [
            'title' => 'Free guide', 'slug' => $resource->slug, 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'paid-transition/guide.pdf', 'is_free' => 0, 'is_published' => 1,
        ])->assertSessionHasNoErrors();

        $resource->refresh();
        $this->assertFalse($resource->is_free);
        $this->assertSame('paid-transition/guide.pdf', $resource->file_path);
        $this->assertSame('local', $asset->fresh()->disk);
        $this->assertTrue(Storage::disk('local')->exists('paid-transition/guide.pdf'));
        $this->assertFalse(Storage::disk('public')->exists('paid-transition/guide.pdf'));

        // Authorized enrolled learner can download; guest and non-enrolled learner cannot.
        $this->actingAs($this->student)->get(route('resources.download', $resource->slug))->assertForbidden();
        app(EnrollmentService::class)->enroll($this->student, $course);
        $this->actingAs($this->student)->get(route('resources.download', $resource->slug))->assertOk();
        auth()->logout();
        $this->get(route('resources.download', $resource->slug))->assertRedirect(route('login'));

        // Shared with a legitimately free resource: preserve the public copy, still copy private.
        $shared = LearningResource::create([
            'title' => 'Shared', 'slug' => 'shared-'.uniqid(), 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'paid-transition/shared.pdf', 'is_free' => true, 'is_published' => true,
        ]);
        LearningResource::create([
            'title' => 'Still free', 'slug' => 'still-free-'.uniqid(), 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'paid-transition/shared.pdf', 'is_free' => true, 'is_published' => true,
        ]);
        Storage::disk('public')->put('paid-transition/shared.pdf', 'shared-content');
        $this->actingAs($this->admin)->put(route('admin.resources.update', $shared), [
            'title' => 'Shared', 'slug' => $shared->slug, 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'paid-transition/shared.pdf', 'is_free' => 0, 'is_published' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Storage::disk('local')->exists('paid-transition/shared.pdf'));
        $this->assertTrue(Storage::disk('public')->exists('paid-transition/shared.pdf'));

        // Missing source file aborts the update without marking content paid.
        $missing = LearningResource::create([
            'title' => 'Missing', 'slug' => 'missing-'.uniqid(), 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'paid-transition/missing.pdf', 'is_free' => true, 'is_published' => true,
        ]);
        $this->actingAs($this->admin)->put(route('admin.resources.update', $missing), [
            'title' => 'Missing', 'slug' => $missing->slug, 'type' => 'pdf', 'course_id' => $course->id,
            'file_path' => 'paid-transition/missing.pdf', 'is_free' => 0, 'is_published' => 1,
        ])->assertSessionHasErrors('file_path');
        $this->assertTrue($missing->fresh()->is_free);
    }

    public function test_negative_callbacks_consume_bounded_verification_budget(): void
    {
        config(['yazd.payment.verification_max_attempts' => 2]);
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course);
        $service->startPayment($order);
        $authority = $order->fresh()->authority;

        $first = $service->handleCallback('test', ['Authority' => $authority, 'Status' => 'NOK']);
        $this->assertSame('pending', $first->order->status);
        $this->assertSame('initiated', $first->payment->status);
        $this->assertSame(1, (int) $first->payment->verification_attempts);

        $second = $service->handleCallback('test', ['Authority' => $authority, 'Status' => 'NOK']);
        $this->assertSame('reconciliation_required', $second->payment->status);
        $this->assertSame('verification_retries_exhausted', $second->payment->payload['reason']);
        $this->assertSame(2, (int) $second->payment->verification_attempts);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertGreaterThan(0, $this->admin->notifications()->count());
        $this->assertSame(0, Enrollment::where('user_id', $this->student->id)->where('course_id', $course->id)->count());

        // A verified late callback still reaches explicit reconciliation, not silent loss.
        $service->resolveReconciliation($second->payment, $this->admin, 'verify', 'Check provider');
        $this->assertSame('verified', $second->payment->fresh()->status);
        $this->assertNotNull($second->payment->fresh()->verified_at);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, Enrollment::where('user_id', $this->student->id)->where('course_id', $course->id)->count());
    }

    public function test_refund_requires_intermediate_states_and_gateway_reference(): void
    {
        $course = Course::where('slug', 'c1-advanced')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($this->student, $course);
        $service->startPayment($order);
        $order = $service->handleCallback('test', ['Authority' => $order->fresh()->authority, 'Status' => 'OK'])->order;
        $refund = $service->requestRefund($order, 50000, 'Partial');

        try {
            $service->updateRefund($refund, 'processed', $this->admin, 'GW-1');
            $this->fail('Refund must pass approved and processing before processed.');
        } catch (PaymentException) {
        }
        $service->updateRefund($refund, 'approved', $this->admin);
        try {
            $service->updateRefund($refund->fresh(), 'processed', $this->admin, 'GW-1');
            $this->fail('Processing state is mandatory.');
        } catch (PaymentException) {
        }
        $service->updateRefund($refund->fresh(), 'processing', $this->admin);
        try {
            $service->updateRefund($refund->fresh(), 'processed', $this->admin, '');
            $this->fail('Gateway reference is mandatory.');
        } catch (PaymentException) {
        }
        $updated = $service->updateRefund($refund->fresh(), 'processed', $this->admin, 'GW-REF-777');
        $this->assertSame('processed', $updated->status);
        $this->assertSame('GW-REF-777', $updated->reference);
        $this->assertSame('partially_refunded', $order->fresh()->status);
        $this->assertNotNull(Refund::find($refund->id)->processed_at);

        // Duplicate processing is idempotent and does not change totals.
        $service->updateRefund($updated, 'processed', $this->admin, 'GW-REF-777');
        $this->assertSame('partially_refunded', $order->fresh()->status);
    }

    public function test_numeric_throttle_buckets_are_independent_per_route(): void
    {
        // Exhaust the contact form bucket. It must not block OTP login for the same IP.
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('contact.store'), ['name' => 'A', 'phone' => '09120000000', 'message' => 'Hello'])->assertRedirect();
        }
        $this->post(route('contact.store'), ['name' => 'A', 'phone' => '09120000000', 'message' => 'Hello'])->assertStatus(429);

        $this->post(route('auth.send'), ['phone' => '09120000002'])->assertRedirect(route('auth.verify'));
    }

    public function test_service_worker_separates_shell_and_page_caches_on_logout(): void
    {
        $sw = file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("const SHELL_CACHE = 'yz-shell-v6'", $sw);
        $this->assertStringContainsString("const PAGE_CACHE = 'yz-public-v6'", $sw);
        $this->assertStringContainsString('keys.filter((k) => k !== SHELL_CACHE)', $sw);
        $this->assertStringContainsString('caches.open(PAGE_CACHE)', $sw);
        $this->assertStringNotContainsString('keys.map((k) => caches.delete(k))', $sw);
    }
}
