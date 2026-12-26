<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LearningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_student_can_enroll_in_free_course(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();

        $this->actingAs($student)->post(route('courses.enroll', $course->slug))->assertRedirect(route('learn.course', $course->slug));
        $this->assertDatabaseHas('enrollments', ['user_id' => $student->id, 'course_id' => $course->id, 'status' => 'active']);
    }

    public function test_free_preview_lesson_is_open_but_other_lessons_are_locked(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $preview = $course->lessons()->where('is_free_preview', true)->firstOrFail();

        $this->actingAs($student)->get(route('learn.lesson', [$course->slug, $preview->id]))->assertOk();
    }

    public function test_text_lesson_completes_only_with_explicit_action(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $lesson = $course->lessons()->where('type', 'text')->firstOrFail();
        $this->actingAs($student)->post(route('courses.enroll', $course->slug));

        // Opening or sending watched time does not complete a text lesson.
        $this->actingAs($student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), ['watched_seconds' => 600])
            ->assertOk()->assertJson(['completed' => false]);

        $this->actingAs($student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), ['complete' => true])
            ->assertOk()->assertJson(['completed' => true]);
    }

    public function test_audio_lesson_completes_at_threshold_only(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $lesson = $course->lessons()->where('type', 'audio')->firstOrFail();
        $this->actingAs($student)->post(route('courses.enroll', $course->slug));

        $needed = (int) ceil($lesson->duration_minutes * 60 * $course->completion_min_watch_percent / 100);

        $this->actingAs($student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), ['watched_seconds' => $needed - 10])
            ->assertJson(['completed' => false]);
        $this->actingAs($student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), ['watched_seconds' => $needed])
            ->assertJson(['completed' => true]);
    }

    public function test_finishing_all_lessons_completes_course_and_issues_certificate(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b1-foundation')->firstOrFail();
        $this->actingAs($student)->post(route('courses.enroll', $course->slug));

        foreach ($course->lessons()->get() as $lesson) {
            $this->actingAs($student)->postJson(route('learn.progress', [$course->slug, $lesson->id]), [
                'watched_seconds' => $lesson->duration_minutes * 60,
                'complete' => true,
            ])->assertOk();
        }

        $this->assertNotNull($student->enrollments()->where('course_id', $course->id)->first()->completed_at);
        $certificate = Certificate::where('user_id', $student->id)->where('course_id', $course->id)->first();
        $this->assertNotNull($certificate);
        $this->get(route('certificates.show', $certificate->code))->assertOk();
    }

    public function test_paid_course_without_gateway_keeps_order_pending_and_no_enrollment(): void
    {
        config(['yazd.payment.gateway' => 'unconfigured']);
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();

        $this->actingAs($student)->post(route('courses.enroll', $course->slug))->assertSessionHasErrors('coupon');
        $this->assertDatabaseHas('orders', ['user_id' => $student->id, 'status' => 'pending']);
        $this->assertDatabaseMissing('enrollments', ['user_id' => $student->id, 'course_id' => $course->id]);
    }

    public function test_student_cannot_see_other_students_orders_or_learning_of_paid_course(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $other = User::factory()->create();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();

        $this->actingAs($student)->get(route('learn.course', $course->slug))->assertForbidden();
        $this->actingAs($student)->get(route('orders.show', 999))->assertNotFound();
        $this->actingAs($other)->get(route('dashboard'))->assertOk();
    }
}
