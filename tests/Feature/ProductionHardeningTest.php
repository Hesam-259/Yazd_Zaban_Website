<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\LearningResource;
use App\Models\Lesson;
use App\Models\MediaAsset;
use App\Models\OtpCode;
use App\Models\Payment;
use App\Models\Question;
use App\Models\User;
use App\Models\VocabularyDeck;
use App\Models\VocabularyWord;
use App\Services\EnrollmentService;
use App\Services\ExerciseService;
use App\Services\MediaService;
use App\Services\OtpService;
use App\Services\PaymentService;
use App\Services\ProtectedFilePrivatizer;
use App\Services\Sms\SmsDriver;
use App\Services\VocabularyService;
use App\Support\ProductionSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ProductionHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['yazd.payment.gateway' => 'test']);
    }

    private function student(): User
    {
        return User::where('role', 'student')->firstOrFail();
    }

    private function admin(): User
    {
        return User::where('role', 'admin')->firstOrFail();
    }

    // ---------- Payment reconciliation ----------

    public function test_reconciliation_required_blocks_direct_pay_post_and_admin_release_is_audited(): void
    {
        $student = $this->student();
        $admin = $this->admin();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($student, $course);
        $init = $service->startPayment($order);
        $payment = Payment::where('authority', $init['authority'])->firstOrFail();
        $payment->update([
            'status' => 'reconciliation_required',
            'payload' => ['reason' => 'manual_review'],
            'verification_attempts' => 1,
        ]);

        // Even a direct POST cannot create another charge while reconciliation is unresolved.
        $this->actingAs($student)->post(route('orders.pay', $order))
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHasErrors('payment');
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());

        // A verified reconciliation payment cannot be released by an administrator.
        $payment->update(['verified_at' => now()]);
        $this->actingAs($admin)->post(route('admin.orders.reconcile', [$order, $payment]), [
            'decision' => 'release',
            'reason' => 'trying to release verified payment',
        ])->assertSessionHasErrors('payment');
        $this->assertSame('reconciliation_required', $payment->fresh()->status);

        // An unverified attempt can be explicitly released with an audit record.
        $payment->update(['verified_at' => null]);
        $this->actingAs($admin)->post(route('admin.orders.reconcile', [$order, $payment]), [
            'decision' => 'release',
            'reason' => 'Provider confirmed no charge.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'payment.reconcile_release')->where('target_id', $payment->id)->exists());
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_exhausted_reconciliation_can_only_be_verified_through_provider_api(): void
    {
        $student = $this->student();
        $admin = $this->admin();
        $course = Course::where('slug', 'c1-advanced')->firstOrFail();
        $service = app(PaymentService::class);
        $order = $service->createOrder($student, $course);
        $init = $service->startPayment($order);
        $payment = Payment::where('authority', $init['authority'])->firstOrFail();
        $payment->update([
            'status' => 'reconciliation_required',
            'verified_at' => null,
            'payload' => ['reason' => 'verification_retries_exhausted', 'verification_callback' => ['Authority' => $payment->authority, 'Status' => 'OK']],
        ]);

        // Admin verify with the deterministic test gateway uses provider verify and activates safely.
        $this->actingAs($admin)->post(route('admin.orders.reconcile', [$order, $payment]), [
            'decision' => 'verify',
            'reason' => 'Checked with gateway.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('verified', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertDatabaseHas('enrollments', ['user_id' => $student->id, 'course_id' => $course->id, 'status' => 'active']);
        $this->assertTrue(AuditLog::where('action', 'payment.reconcile_verify')->exists());
    }

    // ---------- Enrollment cycle and exercise integrity ----------

    public function test_old_cycle_attempt_cannot_block_new_cycle_attempt(): void
    {
        $student = $this->student();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();
        $enrollments = app(EnrollmentService::class);
        $exercises = app(ExerciseService::class);

        $enrollments->enroll($student, $course);
        $firstCycle = $enrollments->activeCycle($student, $course);
        $first = $exercises->startAttempt($student, $exercise);
        $this->assertSame($firstCycle->id, $first->cycle_id);

        $enrollments->revoke($student, $course);
        $this->assertSame('expired', $first->fresh()->status);
        $enrollments->enroll($student, $course, 'free');
        $secondCycle = $enrollments->activeCycle($student, $course);

        $second = $exercises->startAttempt($student, $exercise);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($secondCycle->id, $second->cycle_id);
        $this->assertSame('in_progress', $second->status);
        $this->assertDatabaseHas('exercise_attempts', ['id' => $first->id, 'status' => 'expired']);
    }

    public function test_active_attempt_uses_snapshot_after_exercise_is_unpublished(): void
    {
        $student = $this->student();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();
        app(EnrollmentService::class)->enroll($student, $course);
        $attempt = app(ExerciseService::class)->startAttempt($student, $exercise);
        $question = $exercise->questions()->firstOrFail();
        $originalQuestion = $question->question;
        $exercise->update(['is_published' => false, 'title' => 'Changed title']);
        $question->update(['question' => 'Changed question']);

        $this->actingAs($student)->get(route('exercises.show', $exercise->slug))->assertOk();
        $this->actingAs($student)->post(route('exercises.submit', $exercise->slug), [
            'attempt_id' => $attempt->id,
            'answers' => [$question->id => $question->correct_answer],
        ])->assertRedirect(route('exercises.result', $attempt));
        $graded = $attempt->fresh();
        $this->assertSame('graded', $graded->status);
        $this->assertSame($originalQuestion, collect($graded->question_snapshot)->firstWhere('id', $question->id)['question']);
        $this->assertNotSame('Changed question', collect($graded->question_snapshot)->firstWhere('id', $question->id)['question']);
    }

    public function test_curriculum_snapshot_freezes_lessons_policy_and_protects_required_lessons(): void
    {
        $student = $this->student();
        $admin = $this->admin();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $enrollments = app(EnrollmentService::class);
        $enrollments->enroll($student, $course);
        $cycle = $enrollments->activeCycle($student, $course);
        $required = $cycle->requiredLessonIds();
        $before = $enrollments->progressSummary($student, $course);

        Lesson::create([
            'course_id' => $course->id, 'title' => 'New lesson after enrollment', 'slug' => 'new-after-enroll',
            'type' => 'text', 'content' => 'new', 'duration_minutes' => 15, 'position' => 99,
        ]);
        $course->update([
            'completion_min_watch_percent' => 100,
            'completion_require_exercises' => true,
            'completion_min_watch_percent' => 100,
        ]);

        $cycle->refresh();
        $this->assertSame($required, $cycle->requiredLessonIds());
        $this->assertSame(80, (int) $cycle->completion_min_watch_percent);
        $this->assertFalse((bool) $cycle->completion_require_exercises);
        $after = $enrollments->progressSummary($student, $course);
        $this->assertSame($before['total'], $after['total']);

        // A lesson referenced by a cycle snapshot cannot be deleted.
        $lesson = Lesson::whereIn('id', $required)->firstOrFail();
        $this->actingAs($admin)->delete(route('admin.courses.lessons.destroy', [$course, $lesson]))
            ->assertSessionHasErrors('record');
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id]);
    }

    // ---------- Paid external media policy ----------

    public function test_paid_content_rejects_external_public_media_and_hides_legacy_urls(): void
    {
        $admin = $this->admin();
        $student = $this->student();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();

        // Admin validation rejects external URLs for paid lesson, resource, exercise and question media.
        $this->actingAs($admin)->post(route('admin.courses.lessons.store', $course), [
            'title' => 'External paid video', 'type' => 'video', 'duration_minutes' => 5,
            'media_url' => 'https://cdn.example.com/paid-video.mp4', 'is_free_preview' => 0,
        ])->assertSessionHasErrors('media_url');

        $this->actingAs($admin)->post(route('admin.resources.store'), [
            'title' => 'External paid resource', 'slug' => 'external-paid-resource', 'type' => 'pdf',
            'course_id' => $course->id, 'is_free' => 0, 'is_published' => 1,
            'media_url' => 'https://cdn.example.com/paid.pdf',
        ])->assertSessionHasErrors('media_url');

        $this->actingAs($admin)->post(route('admin.exercises.store'), [
            'title' => 'External paid exercise', 'course_id' => $course->id, 'type' => 'grammar',
            'level' => 'B2', 'difficulty' => 'easy',
            'media_url' => 'https://cdn.example.com/paid.mp3',
        ])->assertSessionHasErrors('media_url');

        $exercise = Exercise::where('course_id', $course->id)->firstOrFail();
        $this->actingAs($admin)->post(route('admin.questions.store'), [
            'exercise_id' => $exercise->id, 'type' => 'multiple_choice', 'question' => 'Listen',
            'options' => "a\nb", 'correct_answer' => 'a', 'points' => 1,
            'audio_url' => 'https://cdn.example.com/question.mp3',
        ])->assertSessionHasErrors('audio_url');

        // A legacy external URL already saved to a paid lesson/resource is not emitted to students.
        $lesson = $course->lessons()->where('type', 'audio')->firstOrFail();
        $lesson->update(['media_url' => 'https://cdn.example.com/legacy-lesson.mp3']);
        $resource = LearningResource::create([
            'title' => 'Legacy paid resource', 'slug' => 'legacy-paid-resource', 'type' => 'pdf',
            'course_id' => $course->id, 'is_free' => false, 'is_published' => true,
            'body' => 'visible body', 'media_url' => 'https://cdn.example.com/legacy.pdf',
        ]);
        app(EnrollmentService::class)->enroll($student, $course);
        $this->actingAs($student)->get(route('learn.lesson', [$course, $lesson]))
            ->assertOk()->assertDontSee('https://cdn.example.com/legacy-lesson.mp3');
        $this->actingAs($student)->get(route('resources.show', $resource->slug))
            ->assertOk()->assertSee('visible body')->assertDontSee('https://cdn.example.com/legacy.pdf');
    }

    // ---------- Media storage and Range ----------

    public function test_privatizer_chunks_updates_media_asset_metadata_and_delete_checks_shared_files(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $admin = $this->admin();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $lesson = $course->lessons()->where('is_free_preview', false)->firstOrFail();
        $lesson->update(['media_url' => '/storage/legacy-audio/lesson.mp3']);
        Storage::disk('public')->put('legacy-audio/lesson.mp3', 'audio-bytes');
        $asset = MediaAsset::create([
            'user_id' => $admin->id, 'disk' => 'public', 'path' => 'legacy-audio/lesson.mp3',
            'original_name' => 'lesson.mp3', 'filename' => 'lesson.mp3', 'mime_type' => 'audio/mpeg', 'size' => 11,
        ]);

        $report = app(ProtectedFilePrivatizer::class)->run();
        $this->assertSame(0, $report['unresolved'], json_encode($report));
        $this->assertSame('local', $asset->fresh()->disk);
        $this->assertSame('legacy-audio/lesson.mp3', $asset->fresh()->path);
        $this->assertSame('legacy-audio/lesson.mp3', $lesson->fresh()->media_url);
        $this->assertTrue(Storage::disk('local')->exists('legacy-audio/lesson.mp3'));
        $this->assertFalse(Storage::disk('public')->exists('legacy-audio/lesson.mp3'));

        // Deleting a media asset that shares its physical path with another record is refused.
        Storage::disk('local')->put('shared/sample.mp3', 'shared');
        $attrs = ['disk' => 'local', 'path' => 'shared/sample.mp3', 'original_name' => 'sample.mp3', 'filename' => 'sample.mp3', 'mime_type' => 'audio/mpeg', 'size' => 6];
        $first = MediaAsset::create($attrs);
        MediaAsset::create($attrs);
        $media = app(MediaService::class);
        $this->assertTrue($media->isInUse($first));
        try {
            $media->delete($first);
            $this->fail('Shared media deletion must be refused.');
        } catch (RuntimeException) {
            $this->assertTrue(MediaAsset::whereKey($first->id)->exists());
            $this->assertTrue(Storage::disk('local')->exists('shared/sample.mp3'));
        }
    }

    public function test_protected_media_handles_empty_files_head_and_multi_range(): void
    {
        Storage::fake('local');
        $student = $this->student();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $lesson = $course->lessons()->where('type', 'audio')->firstOrFail();
        app(EnrollmentService::class)->enroll($student, $course);

        $lesson->update(['media_url' => 'range/empty.mp3']);
        Storage::disk('local')->put('range/empty.mp3', '');
        $url = route('media.protected', ['type' => 'lesson', 'id' => $lesson->id, 'field' => 'media_url']);
        $response = $this->actingAs($student)->get($url);
        $response->assertOk();
        $this->assertSame('0', (string) $response->headers->get('Content-Length'));
        $this->assertSame('', $response->streamedContent());
        $this->actingAs($student)->head($url)->assertOk()->assertHeader('Content-Length', '0');

        $lesson->update(['media_url' => 'range/ten.mp3']);
        Storage::disk('local')->put('range/ten.mp3', '0123456789');
        $url = route('media.protected', ['type' => 'lesson', 'id' => $lesson->id, 'field' => 'media_url']);
        $this->actingAs($student)->head($url)->assertOk()->assertHeader('Content-Length', '10');
        $this->actingAs($student)->get($url, ['Range' => 'bytes=0-1,4-5'])->assertStatus(416);
        $open = $this->actingAs($student)->get($url, ['Range' => 'bytes=6-']);
        $open->assertStatus(206)->assertHeader('Content-Range', 'bytes 6-9/10');
        $this->assertSame('6789', $open->streamedContent());
        $suffix = $this->actingAs($student)->get($url, ['Range' => 'bytes=-3']);
        $suffix->assertStatus(206)->assertHeader('Content-Range', 'bytes 7-9/10');
        $this->assertSame('789', $suffix->streamedContent());
    }

    // ---------- OTP ----------

    public function test_failed_sms_keeps_verification_session_redacts_secrets_and_retries_safely(): void
    {
        config(['yazd.otp.dev_code' => null, 'yazd.otp.sends_per_hour' => 10]);
        $failing = new class implements SmsDriver
        {
            public function send(string $phone, string $message): void
            {
                throw new RuntimeException('Provider error https://api.kavenegar.com/v1/SUPERSECRETKEY123456789012/verify/lookup.json?api_key=LEAKME');
            }

            public function name(): string
            {
                return 'failing';
            }
        };
        $this->app->instance(SmsDriver::class, $failing);

        $this->post(route('auth.send'), ['phone' => '09121119999'])
            ->assertRedirect(route('auth.verify'))
            ->assertSessionHas('otp_phone', '09121119999');
        $this->get(route('auth.verify'))->assertOk()->assertSee('0912****999');

        $otp = OtpCode::where('phone', '09121119999')->firstOrFail();
        $this->assertSame('failed', $otp->delivery_status);
        $error = (string) $otp->last_delivery_error;
        $this->assertStringNotContainsString('SUPERSECRETKEY', $error);
        $this->assertStringNotContainsString('LEAKME', $error);

        // A later retry sends once, and consumed/expired OTPs are never sent.
        $this->travel(1)->minute();
        $success = new class implements SmsDriver
        {
            public array $sent = [];

            public function send(string $phone, string $message): void
            {
                $this->sent[] = compact('phone', 'message');
            }

            public function name(): string
            {
                return 'array';
            }
        };
        $this->assertSame(1, (new OtpService($success))->retryDeliveries());
        $this->assertCount(1, $success->sent);
        $this->assertSame('sent', $otp->fresh()->delivery_status);

        $consumed = OtpCode::create([
            'phone' => '09121118888', 'purpose' => 'login', 'code_hash' => 'x', 'expires_at' => now()->addMinutes(2),
            'max_attempts' => 5, 'delivery_status' => 'pending', 'delivery_payload' => 'x', 'next_delivery_at' => now(),
            'consumed_at' => now(),
        ]);
        $expired = OtpCode::create([
            'phone' => '09121117777', 'purpose' => 'login', 'code_hash' => 'x', 'expires_at' => now()->subMinute(),
            'max_attempts' => 5, 'delivery_status' => 'pending', 'delivery_payload' => 'x', 'next_delivery_at' => now(),
        ]);
        $this->assertSame(0, (new OtpService($success))->retryDeliveries());
        $this->assertSame('pending', $consumed->fresh()->delivery_status);
        $this->assertSame('pending', $expired->fresh()->delivery_status);

        $sanitized = app(OtpService::class)->sanitizeProviderError(new RuntimeException('https://api.kavenegar.com/v1/ABCDEFGHIJKLMNOPQRSTUVWXYZ/verify?api_key=SECRET123'));
        $this->assertStringNotContainsString('ABCDEFGHIJKLMNOPQRSTUVWXYZ', $sanitized);
        $this->assertStringNotContainsString('SECRET123', $sanitized);
    }

    // ---------- Vocabulary ----------

    public function test_private_vocabulary_deck_cannot_be_added_directly_and_reviews_are_idempotent(): void
    {
        $student = $this->student();
        $admin = $this->admin();
        $deck = VocabularyDeck::create([
            'created_by' => $admin->id, 'title' => 'Private deck', 'slug' => 'private-deck-test',
            'level' => 'C1', 'category' => 'general', 'is_public' => false,
        ]);
        $word = VocabularyWord::create([
            'deck_id' => $deck->id, 'word' => 'clandestine', 'meaning_fa' => 'مخفی', 'position' => 1,
        ]);

        $this->actingAs($student)->post(route('vocabulary.add-word', $word))->assertForbidden();
        $this->assertDatabaseMissing('user_vocabulary', ['user_id' => $student->id, 'word_id' => $word->id]);
        $this->actingAs($student)->get(route('vocabulary.deck', $deck->slug))->assertNotFound();
        $this->actingAs($admin)->post(route('vocabulary.add-word', $word))->assertRedirect();
        $this->assertDatabaseHas('user_vocabulary', ['user_id' => $admin->id, 'word_id' => $word->id]);
        $this->actingAs($admin)->get(route('vocabulary.deck', $deck->slug))->assertOk();

        $public = VocabularyWord::whereHas('deck', fn ($q) => $q->where('is_public', true))->firstOrFail();
        $service = app(VocabularyService::class);
        $entry = $service->addWord($student, $public);
        $duplicate = $service->addWord($student, $public);
        $this->assertSame($entry->id, $duplicate->id);

        $this->actingAs($student)->post(route('vocabulary.review'), ['entry_id' => $entry->id, 'result' => 'correct'])->assertRedirect();
        $this->actingAs($student)->post(route('vocabulary.review'), ['entry_id' => $entry->id, 'result' => 'correct'])->assertRedirect();
        $entry->refresh();
        $this->assertSame(2, $entry->box);
        $this->assertSame(1, $entry->correct_count);
        $this->assertSame(1, DB::table('vocabulary_reviews')->where('user_vocabulary_id', $entry->id)->count());

        $this->travel(4)->days();
        $service->review($entry->fresh(), true, $student);
        $this->assertSame(3, $entry->fresh()->box);
        $this->assertSame(2, DB::table('vocabulary_reviews')->where('user_vocabulary_id', $entry->id)->count());
    }

    // ---------- Schema / migration idempotency ----------

    public function test_production_schema_is_idempotent_resumes_partial_backfill_and_has_constraints(): void
    {
        $student = $this->student();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();

        // Simulate a partially applied migration: an enrollment without a cycle mapping and
        // progress/attempt rows whose cycle_id is still NULL.
        $enrollment = Enrollment::create([
            'user_id' => $student->id, 'course_id' => $course->id, 'source' => 'free',
            'status' => 'active', 'enrolled_at' => now(), 'cycle_started_at' => now(),
            'current_cycle_id' => null,
        ]);
        $lesson = $course->lessons()->firstOrFail();
        $progressId = DB::table('lesson_progress')->insertGetId([
            'user_id' => $student->id, 'lesson_id' => $lesson->id, 'course_id' => $course->id,
            'watched_seconds' => 10, 'cycle_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $exercise = Exercise::where('course_id', $course->id)->firstOrFail();
        $attempt = ExerciseAttempt::create([
            'user_id' => $student->id, 'exercise_id' => $exercise->id, 'cycle_id' => null,
            'status' => 'in_progress', 'started_at' => now(),
        ]);

        ProductionSchema::ensure();
        $enrollment->refresh();
        $this->assertNotNull($enrollment->current_cycle_id);
        $this->assertSame($enrollment->current_cycle_id, DB::table('lesson_progress')->where('id', $progressId)->value('cycle_id'));
        $this->assertSame($enrollment->current_cycle_id, $attempt->fresh()->cycle_id);
        $this->assertSame(0, ProductionSchema::audit()['enrollments_without_cycle']);
        $this->assertSame(0, ProductionSchema::audit()['unmapped_attempts']);

        $cycles = DB::table('enrollment_cycles')->where('enrollment_id', $enrollment->id)->count();
        ProductionSchema::ensure();
        $this->assertSame($cycles, DB::table('enrollment_cycles')->where('enrollment_id', $enrollment->id)->count());
        $this->assertSame(0, ProductionSchema::audit()['duplicate_certificate_cycles']);

        $this->assertTrue(Schema::hasIndex('certificates', ['cycle_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('certificates', 'certificates_user_id_index'));
        $this->assertTrue(Schema::hasIndex('lesson_progress', ['user_id', 'lesson_id', 'cycle_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('payments', 'payments_verification_recovery_index'));
    }
}
