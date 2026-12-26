<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\DiscussionSession;
use App\Models\LearningResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_public_pages_return_ok(): void
    {
        $course = Course::published()->firstOrFail();
        $session = DiscussionSession::upcoming()->firstOrFail();
        $article = Article::published()->firstOrFail();
        $resource = LearningResource::published()->firstOrFail();

        $urls = [
            route('home'), route('courses.index'), route('courses.show', $course->slug),
            route('resources.index'), route('resources.show', $resource->slug),
            route('blog.index'), route('blog.show', $article->slug),
            route('discussion.index'), route('discussion.show', $session->slug),
            route('classes.index'), route('placement.index'), route('community.index'),
            route('about'), route('contact'), route('faq'), route('pages.show', 'privacy-policy'),
            route('certificates.verify'), route('login'), route('offline'),
        ];
        foreach ($urls as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_persian_is_default_and_rtl(): void
    {
        $this->get(route('home'))->assertOk()->assertSee('lang="fa"', false)->assertSee('dir="rtl"', false);
    }

    public function test_locale_switch_to_english_is_ltr(): void
    {
        $this->get(route('locale.update', 'en'))->assertRedirect();
        $this->get(route('home'))->assertOk()->assertSee('lang="en"', false)->assertSee('dir="ltr"', false);
    }

    public function test_theme_toggle_stores_choice_in_session(): void
    {
        $this->post(route('theme.update'), ['theme' => 'dark'])->assertRedirect();
        $this->assertSame('dark', session('theme'));
        $this->post(route('theme.update'), ['theme' => 'invalid'])->assertSessionHasErrors('theme');
    }

    public function test_sitemap_lists_published_content(): void
    {
        $course = Course::published()->firstOrFail();
        $this->get(route('sitemap'))->assertOk()->assertSee($course->slug);
    }

    public function test_certificate_verification_page_works(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $course = Course::firstOrFail();
        $certificate = Certificate::create(['user_id' => $student->id, 'course_id' => $course->id, 'code' => 'YZ-TEST-1234', 'issued_at' => now()]);

        $this->get(route('certificates.verify'))->assertOk();
        $this->post(route('certificates.verify.submit'), ['code' => $certificate->code])->assertRedirect(route('certificates.show', $certificate->code));
        $this->get(route('certificates.show', $certificate->code))->assertOk()->assertSee($student->name);
        $this->get(route('certificates.print', $certificate->code))->assertRedirect(route('login'));
    }

    public function test_unknown_page_returns_404(): void
    {
        $this->get('/no-such-page')->assertNotFound();
    }
}
