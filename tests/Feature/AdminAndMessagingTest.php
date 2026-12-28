<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\SettingsController;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\CommunityPost;
use App\Models\Conversation;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminAndMessagingTest extends TestCase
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

    public function test_student_dashboard_and_learner_pages_render(): void
    {
        $this->actingAs($this->student);
        foreach (['dashboard', 'profile.edit', 'notifications.index', 'bookings.index', 'orders.index', 'exercises.index', 'submissions.index', 'vocabulary.index', 'certificates.mine', 'messages.index'] as $name) {
            $this->get(route($name))->assertOk();
        }
    }

    public function test_teacher_pages_render_for_teacher_and_are_forbidden_for_student(): void
    {
        foreach (['teacher.dashboard', 'teacher.courses', 'teacher.sessions', 'teacher.submissions', 'teacher.schedule'] as $name) {
            $this->actingAs($this->student)->get(route($name))->assertForbidden();
            $this->actingAs($this->teacher)->get(route($name))->assertOk();
        }
    }

    public function test_admin_index_pages_render(): void
    {
        $this->actingAs($this->admin);
        $pages = [
            'admin.dashboard', 'admin.courses.index', 'admin.courses.create',
            'admin.users.index', 'admin.users.create', 'admin.categories.index', 'admin.articles.index',
            'admin.pages.index', 'admin.faqs.index', 'admin.homepage-sections.index', 'admin.resources.index',
            'admin.coupons.index', 'admin.discussion-sessions.index', 'admin.class-slots.index',
            'admin.exercises.index', 'admin.questions.index', 'admin.vocabulary-decks.index',
            'admin.vocabulary-words.index', 'admin.placement-questions.index',
            'admin.settings.edit', 'admin.media.index', 'admin.moderation.reviews',
            'admin.moderation.comments', 'admin.moderation.reports', 'admin.moderation.community',
            'admin.orders.index', 'admin.refunds.index', 'admin.newsletter.index', 'admin.logs.index',
            'admin.certificates.index', 'admin.contact-messages.index',
        ];
        foreach ($pages as $name) {
            $this->get(route($name))->assertOk();
        }
        $course = Course::firstOrFail();
        $this->get(route('admin.courses.edit', $course))->assertOk();
        $this->get(route('admin.courses.content', $course))->assertOk();
        $lesson = $course->lessons()->firstOrFail();
        $this->get(route('admin.courses.lessons.edit', [$course, $lesson]))->assertOk();
        $this->get(route('admin.users.edit', $this->student))->assertOk();
        $this->get(route('admin.categories.edit', Category::firstOrFail()))->assertOk();
    }

    public function test_non_admin_cannot_open_admin_pages(): void
    {
        $this->actingAs($this->student)->get(route('admin.dashboard'))->assertForbidden();
        $this->actingAs($this->teacher)->get(route('admin.users.index'))->assertForbidden();
    }

    public function test_admin_can_create_update_and_delete_a_category_with_audit_log(): void
    {
        $this->actingAs($this->admin);
        $this->post(route('admin.categories.store'), [
            'name_fa' => 'دسته آزمایشی', 'name_en' => 'Test category', 'type' => 'course', 'slug' => 'test-category',
        ])->assertRedirect(route('admin.categories.index'));
        $category = Category::where('name_en', 'Test category')->firstOrFail();
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.categories.create']);

        $this->put(route('admin.categories.update', $category), [
            'name_fa' => 'دسته آزمایشی', 'name_en' => 'Renamed category', 'type' => 'course', 'slug' => 'test-category',
        ])->assertRedirect(route('admin.categories.index'));
        $this->assertSame('Renamed category', $category->fresh()->name_en);

        $this->delete(route('admin.categories.destroy', $category))->assertRedirect(route('admin.categories.index'));
        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
        $this->assertTrue(AuditLog::where('action', 'admin.categories.delete')->exists());
    }

    public function test_admin_cannot_delete_own_account(): void
    {
        $this->actingAs($this->admin);
        $this->from(route('admin.users.index'))->delete(route('admin.users.destroy', $this->admin))->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('users', ['id' => $this->admin->id]);
        $this->assertSame(0, User::where('id', $this->admin->id)->count() - 1);
    }

    public function test_admin_can_add_chapter_and_lesson_to_course(): void
    {
        $this->actingAs($this->admin);
        $course = Course::firstOrFail();

        $this->post(route('admin.courses.chapters.store', $course), ['title' => 'New chapter'])->assertRedirect();
        $chapter = $course->chapters()->where('title', 'New chapter')->firstOrFail();

        $this->post(route('admin.courses.lessons.store', $course), [
            'title' => 'New lesson', 'type' => 'text', 'content' => 'Hello learners',
            'duration_minutes' => 10, 'chapter_id' => $chapter->id,
        ])->assertRedirect();
        $this->assertDatabaseHas('lessons', ['course_id' => $course->id, 'chapter_id' => $chapter->id, 'title' => 'New lesson']);
    }

    public function test_settings_update_persists_checkboxes_and_colors(): void
    {
        $this->actingAs($this->admin);
        $defaults = config('yazd.public_defaults');
        $payload = [];
        foreach ($defaults as $key => $value) {
            $payload[$key] = $value;
        }
        $payload['brand_primary'] = '#123456';
        $payload['brand_accent'] = '#abcdef';
        $payload['brand_surface'] = '#ffffff';
        $payload['brand_ink'] = '#000000';
        $payload['default_locale'] = 'fa';
        $payload['timezone'] = 'Asia/Tehran';
        foreach (SettingsController::BOOLEAN_KEYS as $key) {
            unset($payload[$key]);
        }
        $payload['site_name_fa'] = 'یزد زبان تست';
        $payload['not_a_real_key'] = 'ignored';

        $this->put(route('admin.settings.update'), $payload)->assertRedirect();
        $this->assertSame('یزد زبان تست', site_setting('site_name_fa'));
        $this->assertFalse((bool) site_setting('feature_blog'));
        $this->get(route('blog.index'))->assertNotFound();
    }

    public function test_media_upload_rejects_php_and_accepts_png(): void
    {
        Storage::fake('public');
        $this->actingAs($this->admin);

        $bad = UploadedFile::fake()->create('shell.php', 1, 'application/x-php');
        $this->post(route('admin.media.store'), ['file' => $bad, 'group' => 'image'])->assertSessionHasErrors('file');
        $this->assertDatabaseCount('media_assets', 0);

        $good = UploadedFile::fake()->image('cover.png', 20, 20);
        $this->post(route('admin.media.store'), ['file' => $good, 'group' => 'image', 'alt_text' => 'Cover'])->assertSessionHasNoErrors();
        $asset = MediaAsset::firstOrFail();
        $this->assertSame('image/png', $asset->mime_type);
        Storage::disk('public')->assertExists($asset->path);
    }

    public function test_student_cannot_message_teacher_before_enrollment(): void
    {
        $course = Course::where('teacher_id', $this->teacher->id)->firstOrFail();
        $this->actingAs($this->student)->post(route('messages.start'), ['teacher_id' => $this->teacher->id, 'body' => 'Hi'])->assertForbidden();
        $this->assertDatabaseCount('conversations', 0);

        Enrollment::create(['user_id' => $this->student->id, 'course_id' => $course->id, 'source' => 'free', 'status' => 'active', 'enrolled_at' => now()]);

        $this->post(route('messages.start'), ['teacher_id' => $this->teacher->id, 'body' => 'Hello teacher'])->assertRedirect();
        $conversation = Conversation::firstOrFail();
        $this->assertDatabaseHas('messages', ['conversation_id' => $conversation->id, 'sender_id' => $this->student->id, 'body' => 'Hello teacher']);

        $this->actingAs($this->teacher)->post(route('messages.store', $conversation), ['body' => 'Hello student'])->assertRedirect(route('messages.show', $conversation));
        $this->assertDatabaseHas('messages', ['conversation_id' => $conversation->id, 'sender_id' => $this->teacher->id, 'body' => 'Hello student']);

        $other = User::create(['name' => 'Other', 'phone' => '09120000099', 'role' => 'student', 'is_active' => true]);
        $this->actingAs($other)->get(route('messages.show', $conversation))->assertForbidden();
        $this->actingAs($other)->post(route('messages.store', $conversation), ['body' => 'Intruder'])->assertForbidden();
        $this->assertDatabaseMissing('messages', ['body' => 'Intruder']);
    }

    public function test_profile_update_validates_and_saves(): void
    {
        $this->actingAs($this->student);
        $this->put(route('profile.update'), ['name' => '', 'locale' => 'xx', 'theme' => 'neon'])->assertSessionHasErrors(['name', 'locale', 'theme']);

        $this->put(route('profile.update'), [
            'name' => 'دانشجوی آزمایشی', 'phone' => $this->student->phone, 'email' => 'student@example.com',
            'locale' => 'en', 'theme' => 'dark', 'cefr_level' => 'B1', 'headline' => 'Learner', 'bio' => 'About me',
        ])->assertSessionHasNoErrors();
        $this->student->refresh();
        $this->assertSame('دانشجوی آزمایشی', $this->student->name);
        $this->assertSame('en', $this->student->locale);
        $this->assertSame('dark', $this->student->theme);
    }

    public function test_community_post_requires_login_and_cannot_be_moderated_by_student(): void
    {
        $this->post(route('community.store'), ['title' => 'Guest', 'body' => 'Hi', 'category' => 'general', 'type' => 'discussion'])->assertRedirect(route('login'));
        $this->assertDatabaseCount('community_posts', 0);

        $this->actingAs($this->student)->post(route('community.store'), ['title' => 'My question', 'body' => 'How to study?', 'category' => 'general', 'type' => 'question'])->assertRedirect();
        $post = CommunityPost::where('title', 'My question')->firstOrFail();
        // New posts wait for moderation by default.
        $this->assertSame('pending', $post->fresh()->status);

        $this->actingAs($this->student)->post(route('admin.moderation.posts.update', $post), ['status' => 'hidden'])->assertForbidden();
        $this->assertSame('pending', $post->fresh()->status);

        $this->actingAs($this->admin)->post(route('admin.moderation.posts.update', $post), ['status' => 'published'])->assertRedirect();
        $this->assertSame('published', $post->fresh()->status);

        $this->actingAs($this->admin)->post(route('admin.moderation.posts.update', $post), ['status' => 'hidden'])->assertRedirect();
        $this->assertSame('hidden', $post->fresh()->status);
    }
}
