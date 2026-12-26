<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_guest_is_redirected_from_dashboard(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_student_cannot_open_admin_or_teacher_panels(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $this->actingAs($student)->get(route('admin.dashboard'))->assertForbidden();
        $this->actingAs($student)->get(route('teacher.dashboard'))->assertForbidden();
    }

    public function test_teacher_can_open_teacher_panel_but_not_admin_panel(): void
    {
        $teacher = User::where('role', 'teacher')->firstOrFail();
        $this->actingAs($teacher)->get(route('teacher.dashboard'))->assertOk();
        $this->actingAs($teacher)->get(route('admin.dashboard'))->assertForbidden();
    }

    public function test_admin_can_open_admin_dashboard(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('admin.courses.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk();
    }

    public function test_inactive_user_is_logged_out(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $student->update(['is_active' => false]);
        $this->actingAs($student)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_paid_course_lessons_require_enrollment(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::where('slug', 'b2-fluency')->firstOrFail();
        $lesson = $course->lessons()->where('is_free_preview', false)->firstOrFail();

        $this->actingAs($student)->get(route('learn.lesson', [$course->slug, $lesson->id]))->assertForbidden();
    }
}
