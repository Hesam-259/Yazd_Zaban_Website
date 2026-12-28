<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\NewsletterSubscriber;
use App\Models\PlacementQuestion;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommunityNewsletterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_newsletter_requires_consent_and_stores_subscriber(): void
    {
        $this->post(route('newsletter.subscribe'), ['email' => 'reader@example.com'])->assertSessionHasErrors('consent');
        $this->assertDatabaseCount('newsletter_subscribers', 0);

        $this->post(route('newsletter.subscribe'), ['email' => 'Reader@Example.com', 'consent' => '1'])->assertRedirect();
        $subscriber = NewsletterSubscriber::firstOrFail();
        $this->assertSame('reader@example.com', $subscriber->email);
        $this->assertNotNull($subscriber->consented_at);
        $this->assertNull($subscriber->unsubscribed_at);
    }

    public function test_unsubscribe_link_requires_post_confirmation_and_is_idempotent(): void
    {
        $this->post(route('newsletter.subscribe'), ['email' => 'reader@example.com', 'consent' => '1']);
        $subscriber = NewsletterSubscriber::firstOrFail();

        // GET shows a confirmation page only; link previews cannot unsubscribe.
        $this->get(route('newsletter.unsubscribe', $subscriber->token))->assertOk()->assertSee('Confirm');
        $this->assertNull($subscriber->fresh()->unsubscribed_at);

        $this->post(route('newsletter.unsubscribe.confirm', $subscriber->token))->assertOk();
        $this->assertNotNull($subscriber->fresh()->unsubscribed_at);
        $this->post(route('newsletter.unsubscribe.confirm', $subscriber->token))->assertOk();
        $this->assertDatabaseHas('newsletter_consents', ['subscriber_id' => $subscriber->id, 'action' => 'subscribed']);
        $this->assertDatabaseHas('newsletter_consents', ['subscriber_id' => $subscriber->id, 'action' => 'unsubscribed']);
    }

    public function test_contact_form_stores_message_and_honeypot_blocks_bots(): void
    {
        $this->post(route('contact.store'), ['name' => 'Ali', 'email' => 'ali@example.com', 'subject' => 'Hello', 'message' => 'Test message'])->assertRedirect(route('contact'));
        $this->assertDatabaseHas('contact_messages', ['email' => 'ali@example.com', 'is_read' => false]);

        $this->post(route('contact.store'), ['name' => 'Bot', 'email' => 'bot@example.com', 'subject' => 'Spam', 'message' => 'Buy', 'website' => 'http://spam.example']);
        $this->assertDatabaseMissing('contact_messages', ['email' => 'bot@example.com']);
    }

    public function test_placement_test_grades_and_recommends_level(): void
    {
        $answers = PlacementQuestion::orderBy('position')->pluck('correct_answer', 'id')->all();
        // Correct answers for B1 and B2 only.
        $questions = PlacementQuestion::orderBy('position')->get();
        foreach ($questions as $question) {
            if (in_array($question->level, ['C1', 'C2'], true)) {
                $answers[$question->id] = 'wrong';
            }
        }

        $this->post(route('placement.submit'), ['answers' => $answers])->assertRedirect(route('placement.result'));
        $result = session('placement_result');
        $this->assertNotNull($result);
        $this->assertSame('B2', $result['level'] ?? $result['recommended_level'] ?? null);
        $this->get(route('placement.result'))->assertOk();
    }

    public function test_blog_comment_is_pending_until_moderated(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $article = Article::published()->firstOrFail();

        $this->actingAs($student)->post(route('blog.comment', $article->slug), ['body' => 'Great article!'])->assertRedirect();
        $this->assertDatabaseHas('article_comments', ['article_id' => $article->id, 'user_id' => $student->id, 'status' => 'pending']);
        $this->get(route('blog.show', $article->slug))->assertOk()->assertDontSee('Great article!');
    }

    public function test_inactive_feature_flag_hides_page(): void
    {
        Setting::put('feature_blog', '0', 'feature');
        $this->get(route('blog.index'))->assertNotFound();
    }
}
