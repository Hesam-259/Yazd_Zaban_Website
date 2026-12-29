<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Question;
use App\Models\User;
use App\Models\VocabularyWord;
use App\Services\ExerciseService;
use App\Services\VocabularyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExerciseVocabularyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function enrollInExerciseCourse(User $student, Exercise $exercise): void
    {
        if ($exercise->course_id) {
            Enrollment::query()->firstOrCreate(
                ['user_id' => $student->id, 'course_id' => $exercise->course_id],
                ['source' => 'free', 'status' => 'active', 'enrolled_at' => now()],
            );
        }
    }

    public function test_objective_exercise_is_graded_automatically(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();
        $this->enrollInExerciseCourse($student, $exercise);
        $answers = [];
        foreach ($exercise->questions as $question) {
            $answers[$question->id] = $question->correct_answer;
        }
        $answers[$exercise->questions->first()->id] = 'wrong';

        $this->actingAs($student)->post(route('exercises.start', $exercise->slug))->assertRedirect();
        $attempt = ExerciseAttempt::where('user_id', $student->id)->where('status', 'in_progress')->firstOrFail();
        $response = $this->actingAs($student)->post(route('exercises.submit', $exercise->slug), ['attempt_id' => $attempt->id, 'answers' => $answers]);
        $attempt->refresh();
        $response->assertRedirect(route('exercises.result', $attempt));

        $this->assertSame('graded', $attempt->status);
        $this->assertEquals(2.0, (float) $attempt->score);
        $this->assertEquals(3.0, (float) $attempt->max_score);
        $this->assertFalse($attempt->needs_manual_grading);
        $this->actingAs($student)->get(route('exercises.result', $attempt))->assertOk();
    }

    public function test_fill_blank_accepts_alternatives_case_insensitively(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $exercise = Exercise::where('slug', 'b1-present-simple-demo')->firstOrFail();
        $question = $exercise->questions->first();
        $question->update(['type' => 'fill_blank', 'correct_answer' => 'goes|is going']);

        $service = app(ExerciseService::class);
        $started = $service->startAttempt($student, $exercise);
        $attempt = $service->submit($student, $exercise, [$question->id => '  Is   Going '], $started->id)['attempt'];
        $detail = $attempt->answers[$question->id];
        $this->assertTrue($detail['correct']);
    }

    public function test_writing_exercise_goes_to_manual_review(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $exercise = Exercise::where('slug', 'b2-writing-self-intro-demo')->firstOrFail();
        $this->enrollInExerciseCourse($student, $exercise);
        $question = Question::create(['exercise_id' => $exercise->id, 'type' => 'essay', 'question' => 'Write about yourself', 'correct_answer' => '', 'points' => 10]);

        $this->actingAs($student)->post(route('exercises.start', $exercise->slug))->assertRedirect();
        $attempt = ExerciseAttempt::where('user_id', $student->id)->where('status', 'in_progress')->firstOrFail();
        $this->actingAs($student)->post(route('exercises.submit', $exercise->slug), ['attempt_id' => $attempt->id, 'answers' => [$question->id => 'My name is ...']]);
        $attempt->refresh();
        $this->assertTrue($attempt->needs_manual_grading);
        $this->assertSame('submitted', $attempt->status);
        $this->assertNull($attempt->score);
    }

    public function test_vocabulary_intervals_follow_leitner_boxes(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $word = VocabularyWord::firstOrFail();
        $service = app(VocabularyService::class);

        $entry = $service->addWord($student, $word);
        $this->assertSame(1, $entry->box);
        $this->assertTrue($entry->due_at->lte(now()));

        $service->review($entry, true);
        $entry->refresh();
        $this->assertSame(2, $entry->box);
        $this->assertSame(3, $entry->interval_days);
        $this->assertTrue($entry->due_at->between(now()->addDays(2), now()->addDays(3)->addMinute()));

        // Early replay is ignored; advance to the due time before the next review.
        $service->review($entry, false);
        $this->assertSame(2, $entry->fresh()->box);
        $this->travel(3)->days();
        $entry->refresh();
        $service->review($entry, false);
        $entry->refresh();
        $this->assertSame(1, $entry->box);
        $this->assertSame('difficult', $entry->status);
        $this->assertSame(1, $entry->wrong_count);
    }

    public function test_vocabulary_http_flow_add_review_and_list(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $word = VocabularyWord::firstOrFail();

        $this->actingAs($student)->post(route('vocabulary.add-word', $word))->assertRedirect();
        $this->assertDatabaseHas('user_vocabulary', ['user_id' => $student->id, 'word_id' => $word->id]);

        $this->actingAs($student)->get(route('vocabulary.study'))->assertOk();
        $entry = $student->vocabulary()->firstOrFail();
        $this->actingAs($student)->post(route('vocabulary.review'), ['entry_id' => $entry->id, 'result' => 'correct'])->assertRedirect();
        $this->assertSame(2, $entry->fresh()->box);

        $this->actingAs($student)->get(route('vocabulary.mine'))->assertOk();
        $this->actingAs($student)->get(route('vocabulary.index'))->assertOk();
    }

    public function test_vocabulary_review_cannot_touch_other_users_entry(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $other = User::factory()->create();
        $word = VocabularyWord::firstOrFail();
        $entry = app(VocabularyService::class)->addWord($other, $word);

        $this->actingAs($student)->post(route('vocabulary.review'), ['entry_id' => $entry->id, 'result' => 'correct'])->assertNotFound();
    }
}
