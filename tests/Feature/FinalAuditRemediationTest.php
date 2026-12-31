<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentCycle;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\MediaAsset;
use App\Models\Question;
use App\Models\Submission;
use App\Models\User;
use App\Services\ExerciseService;
use App\Services\MediaService;
use App\Services\ProtectedFilePrivatizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FinalAuditRemediationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::where('role', 'admin')->firstOrFail();
        $this->teacher = User::where('role', 'teacher')->firstOrFail();
        $this->student = User::where('role', 'student')->firstOrFail();
    }

    private function course(array $overrides = []): Course
    {
        return Course::create($overrides + [
            'teacher_id' => $this->teacher->id,
            'created_by' => $this->admin->id,
            'title' => 'Audit Course', 'slug' => 'audit-course-'.uniqid(),
            'description' => 'Course', 'level' => 'B1', 'price' => 0,
            'status' => 'published', 'completion_min_watch_percent' => 80,
            'completion_require_exercises' => false, 'certificate_enabled' => true,
        ]);
    }

    private function lesson(Course $course, array $overrides = []): Lesson
    {
        return Lesson::create($overrides + [
            'course_id' => $course->id, 'title' => 'Lesson', 'slug' => 'lesson-'.uniqid(),
            'type' => 'video', 'content' => 'Watch', 'duration_minutes' => 1,
            'position' => 1, 'is_free_preview' => false,
        ]);
    }

    private function adminPayload(Course $course, int $price): array
    {
        return [
            'title' => $course->title, 'slug' => $course->slug, 'description' => $course->description,
            'level' => $course->level, 'teacher_id' => $course->teacher_id,
            'price' => $price, 'sale_price' => null, 'status' => 'published',
            'completion_min_watch_percent' => 80, 'completion_require_exercises' => 0,
            'certificate_enabled' => 1,
        ];
    }

    public function test_privatizer_matches_exact_paths_not_basenames_or_like_wildcards(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $paidCourse = $this->course(['price' => 100]);
        $freeCourse = $this->course(['price' => 0]);
        $paidLesson = $this->lesson($paidCourse, ['media_url' => '/storage/paid/lesson.mp4']);
        $freeLesson = $this->lesson($freeCourse, ['media_url' => '/storage/free/lesson.mp4', 'is_free_preview' => true]);
        Storage::disk('public')->put('paid/lesson.mp4', 'paid-bytes');
        Storage::disk('public')->put('free/lesson.mp4', 'free-bytes');

        $result = app(ProtectedFilePrivatizer::class)->privatizeReference(
            $paidLesson->media_url,
            ['table' => 'lessons', 'id' => $paidLesson->id],
        );
        $this->assertTrue($result['ok'], (string) $result['message']);
        $this->assertFalse(Storage::disk('public')->exists('paid/lesson.mp4'), 'Paid basename must not keep the public copy.');
        $this->assertTrue(Storage::disk('public')->exists('free/lesson.mp4'), 'Unrelated free file must stay public.');

        // SQL LIKE treats "_" as a wildcard. Exact comparison must not be fooled by it.
        $wildcardPaid = $this->lesson($paidCourse, ['media_url' => '/storage/paid/a_b.mp4', 'position' => 2]);
        $wildcardFree = $this->lesson($freeCourse, ['media_url' => '/storage/free/axb.mp4', 'is_free_preview' => true, 'position' => 2]);
        Storage::disk('public')->put('paid/a_b.mp4', 'paid-underscore');
        Storage::disk('public')->put('free/axb.mp4', 'free-other');

        $result = app(ProtectedFilePrivatizer::class)->privatizeReference(
            $wildcardPaid->media_url,
            ['table' => 'lessons', 'id' => $wildcardPaid->id],
        );
        $this->assertTrue($result['ok']);
        $this->assertFalse(Storage::disk('public')->exists('paid/a_b.mp4'));
        $this->assertTrue(Storage::disk('public')->exists('free/axb.mp4'));

        // A truly shared physical path keeps its public copy while public content references it.
        $sharedPaid = $this->lesson($paidCourse, ['media_url' => '/storage/shared/sample.mp4', 'position' => 3]);
        $sharedFree = $this->lesson($freeCourse, ['media_url' => 'storage/shared/sample.mp4', 'is_free_preview' => true, 'position' => 3]);
        Storage::disk('public')->put('shared/sample.mp4', 'shared-bytes');
        $result = app(ProtectedFilePrivatizer::class)->privatizeReference(
            $sharedPaid->media_url,
            ['table' => 'lessons', 'id' => $sharedPaid->id],
        );
        $this->assertTrue($result['ok']);
        $this->assertTrue(Storage::disk('public')->exists('shared/sample.mp4'));
        $this->assertTrue(Storage::disk('local')->exists('shared/sample.mp4'));
    }

    public function test_failed_course_conversion_restores_public_files_and_can_be_retried(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $course = $this->course(['price' => 0]);
        $first = $this->lesson($course, ['media_url' => '/storage/course/a.mp4', 'position' => 1]);
        $second = $this->lesson($course, ['media_url' => '/storage/course/b.mp4', 'position' => 2]);
        Storage::disk('public')->put('course/a.mp4', 'first');

        $this->actingAs($this->admin)->put(route('admin.courses.update', $course), $this->adminPayload($course, 100))
            ->assertSessionHasErrors('price');
        $this->assertSame(0, (int) $course->fresh()->price);
        $this->assertTrue(Storage::disk('public')->exists('course/a.mp4'), 'Earlier files must stay public after a later failure.');
        $this->assertSame('/storage/course/a.mp4', $first->fresh()->media_url);
        $this->assertSame('/storage/course/b.mp4', $second->fresh()->media_url);

        // Fix the missing file and retry the same conversion.
        Storage::disk('public')->put('course/b.mp4', 'second');
        $this->actingAs($this->admin)->put(route('admin.courses.update', $course), $this->adminPayload($course, 100))
            ->assertSessionHasNoErrors();
        $this->assertSame(100, (int) $course->fresh()->price);
        $this->assertSame('course/a.mp4', $first->fresh()->media_url);
        $this->assertSame('course/b.mp4', $second->fresh()->media_url);
        $this->assertTrue(Storage::disk('local')->exists('course/a.mp4'));
        $this->assertTrue(Storage::disk('local')->exists('course/b.mp4'));
        $this->assertFalse(Storage::disk('public')->exists('course/a.mp4'));
        $this->assertFalse(Storage::disk('public')->exists('course/b.mp4'));
    }

    public function test_course_conversion_keeps_shared_file_for_free_course(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $paid = $this->course(['price' => 0]);
        $free = $this->course(['price' => 0]);
        $paidLesson = $this->lesson($paid, ['media_url' => '/storage/shared/same.mp4']);
        $freeLesson = $this->lesson($free, ['media_url' => '/storage/shared/same.mp4', 'is_free_preview' => true]);
        Storage::disk('public')->put('shared/same.mp4', 'same');

        $this->actingAs($this->admin)->put(route('admin.courses.update', $paid), $this->adminPayload($paid, 50))
            ->assertSessionHasNoErrors();
        $this->assertTrue(Storage::disk('public')->exists('shared/same.mp4'));
        $this->assertTrue(Storage::disk('local')->exists('shared/same.mp4'));
        $this->assertSame('shared/same.mp4', $paidLesson->fresh()->media_url);
        $this->assertSame('/storage/shared/same.mp4', $freeLesson->fresh()->media_url);
    }

    public function test_media_cleanup_checks_exact_paths_and_attempt_snapshots(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $course = $this->course(['price' => 0]);
        $lesson = $this->lesson($course, ['media_url' => 'other/same_name.mp3']);
        $asset = MediaAsset::create([
            'user_id' => $this->admin->id, 'disk' => 'local', 'path' => 'owner/same_name.mp3',
            'original_name' => 'same_name.mp3', 'filename' => 'same_name.mp3',
            'mime_type' => 'audio/mpeg', 'size' => 4,
        ]);
        Storage::disk('local')->put('owner/same_name.mp3', 'mine');
        Storage::disk('local')->put('other/same_name.mp3', 'other');

        // A different directory with the same basename is not a reference.
        $this->assertFalse(app(MediaService::class)->isInUse($asset));
        app(MediaService::class)->delete($asset);
        $this->assertFalse(Storage::disk('local')->exists('owner/same_name.mp3'));
        $this->assertTrue(Storage::disk('local')->exists('other/same_name.mp3'));

        // SQL LIKE "_" wildcard does not make a different path count as a reference.
        $underscore = MediaAsset::create([
            'user_id' => $this->admin->id, 'disk' => 'local', 'path' => 'owner/a_b.mp3',
            'original_name' => 'a_b.mp3', 'filename' => 'a_b.mp3',
            'mime_type' => 'audio/mpeg', 'size' => 3,
        ]);
        $lesson->update(['media_url' => 'other/axb.mp3']);
        Storage::disk('local')->put('owner/a_b.mp3', 'one');
        $this->assertFalse(app(MediaService::class)->isInUse($underscore));

        // Exact shared path is detected.
        $lesson->update(['media_url' => 'storage/owner/a_b.mp3']);
        $this->assertTrue(app(MediaService::class)->isInUse($underscore));
    }

    public function test_certificate_reconciliation_processes_records_after_first_500(): void
    {
        $course = $this->course(['certificate_enabled' => true, 'completion_require_exercises' => false]);
        $lesson = $this->lesson($course, ['type' => 'text']);
        $now = now();
        $policy = [
            'completion_min_watch_percent' => 80,
            'completion_require_exercises' => false,
            'certificate_enabled' => true,
            'lesson_durations' => [(string) $lesson->id => 60],
        ];

        for ($i = 0; $i < 505; $i++) {
            $user = User::create([
                'name' => 'Bulk '.$i,
                'phone' => '0999'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
                'role' => 'student',
                'password' => 'secret-password',
                'is_active' => true,
            ]);
            $enrollment = Enrollment::create([
                'user_id' => $user->id, 'course_id' => $course->id, 'source' => 'free',
                'status' => 'active', 'enrolled_at' => $now, 'completed_at' => $now,
            ]);
            $cycle = EnrollmentCycle::create([
                'enrollment_id' => $enrollment->id, 'user_id' => $user->id, 'course_id' => $course->id,
                'source' => 'free', 'status' => 'completed', 'started_at' => $now, 'completed_at' => $now,
                'curriculum_version' => 'v1', 'required_lesson_ids' => [$lesson->id],
                'required_exercise_ids' => [], 'completion_policy' => $policy,
                'completion_min_watch_percent' => 80, 'completion_require_exercises' => false,
            ]);
            $enrollment->update(['current_cycle_id' => $cycle->id]);
            LessonProgress::create([
                'user_id' => $user->id, 'lesson_id' => $lesson->id, 'course_id' => $course->id,
                'cycle_id' => $cycle->id, 'watched_seconds' => 60, 'last_position_seconds' => 60,
                'completed_at' => $now, 'last_activity_at' => $now,
            ]);
        }

        $this->assertSame(0, Artisan::call('certificates:reconcile', ['--chunk' => 100]));
        $this->assertSame(505, Certificate::where('course_id', $course->id)->count());
        $this->assertStringContainsString('505 scanned, 505 issued', Artisan::output());

        // Idempotent rerun creates no duplicate rows.
        $this->assertSame(0, Artisan::call('certificates:reconcile', ['--chunk' => 100]));
        $this->assertSame(505, Certificate::where('course_id', $course->id)->count());
    }

    public function test_exercise_attempt_is_blocked_when_media_snapshot_cannot_be_verified(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $exercise = Exercise::create([
            'title' => 'Media exercise', 'slug' => 'media-exercise-'.uniqid(), 'type' => 'listening',
            'level' => 'B1', 'difficulty' => 'easy', 'is_published' => true,
        ]);
        $question = Question::create([
            'exercise_id' => $exercise->id, 'type' => 'multiple_choice', 'question' => 'Listen',
            'options' => ['a', 'b'], 'correct_answer' => 'a', 'points' => 1, 'position' => 1,
            'audio_url' => 'questions/missing.mp3',
        ]);

        try {
            app(ExerciseService::class)->startAttempt($this->student, $exercise);
            $this->fail('An attempt must not be created when its media snapshot fails.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('media', $e->errors());
        }
        $this->assertSame(0, ExerciseAttempt::where('exercise_id', $exercise->id)->count());

        // A corrupted content-addressed snapshot is replaced and verified.
        Storage::disk('local')->put('questions/audio.mp3', 'real-audio-content');
        $question->update(['audio_url' => 'questions/audio.mp3']);
        $hash = hash_file('sha256', Storage::disk('local')->path('questions/audio.mp3'));
        Storage::disk('local')->put('attempt-media/'.$hash.'.mp3', 'corrupted');
        $attempt = app(ExerciseService::class)->startAttempt($this->student, $exercise);
        $snapshot = $attempt->question_snapshot[0]['audio_media'] ?? null;
        $this->assertSame('attempt-media/'.$hash.'.mp3', $snapshot['path'] ?? null);
        $this->assertSame('real-audio-content', Storage::disk('local')->get($snapshot['path']));
    }

    public function test_speaking_upload_stores_canonical_extension_from_detected_content_and_rejects_fake_audio(): void
    {
        Storage::fake('local');
        $tmp = tempnam(sys_get_temp_dir(), 'wav');
        // Minimal PCM WAV header and one sample. Detected content is WAV even if named .ogg.
        $header = 'RIFF'.pack('V', 36).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1)
            .pack('V', 8000).pack('V', 8000).pack('v', 1).pack('v', 8).'data'.pack('V', 1)."\x80";
        file_put_contents($tmp, $header);
        $upload = new UploadedFile($tmp, 'recording.ogg', 'audio/ogg', null, true);

        $this->actingAs($this->student)->post(route('submissions.store'), [
            'type' => 'speaking', 'audio' => $upload,
        ])->assertRedirect();

        $submission = Submission::where('user_id', $this->student->id)->latest('id')->firstOrFail();
        $this->assertStringEndsWith('.wav', $submission->audio_path);
        $this->assertTrue(Storage::disk('local')->exists($submission->audio_path));

        $badTmp = tempnam(sys_get_temp_dir(), 'bad');
        file_put_contents($badTmp, '<?php echo "executed"; ?>');
        $bad = new UploadedFile($badTmp, 'fake.ogg', 'audio/ogg', null, true);
        $before = Submission::count();
        $this->actingAs($this->student)->post(route('submissions.store'), [
            'type' => 'speaking', 'audio' => $bad,
        ])->assertSessionHasErrors('audio');
        $this->assertSame($before, Submission::count());
    }
}
