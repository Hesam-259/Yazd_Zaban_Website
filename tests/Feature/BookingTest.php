<?php

namespace Tests\Feature;

use App\Exceptions\BookingException;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Setting;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function makeSession(array $attrs = []): DiscussionSession
    {
        return DiscussionSession::create(array_merge([
            'title' => 'Test Session', 'slug' => 'test-session-'.uniqid(), 'level' => 'B1',
            'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHour(),
            'format' => 'online', 'capacity' => 1, 'price' => 0, 'status' => 'scheduled', 'is_published' => true,
        ], $attrs));
    }

    public function test_free_session_booking_and_duplicate_prevention(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $session = $this->makeSession();

        $this->actingAs($student)->post(route('bookings.discussion.store', $session->slug))->assertRedirect(route('bookings.index'));
        $this->assertDatabaseHas('discussion_registrations', ['discussion_session_id' => $session->id, 'user_id' => $student->id, 'status' => 'confirmed']);

        $this->actingAs($student)->post(route('bookings.discussion.store', $session->slug))->assertSessionHasErrors('booking');
        $this->assertSame(1, DiscussionRegistration::where('discussion_session_id', $session->id)->count());
    }

    public function test_full_session_puts_next_user_on_waitlist_and_cancel_promotes(): void
    {
        $service = app(BookingService::class);
        $session = $this->makeSession(['capacity' => 1]);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $third = User::factory()->create();

        $r1 = $service->bookDiscussion($first, $session);
        $this->assertSame('confirmed', $r1->status);

        $r2 = $service->bookDiscussion($second, $session);
        $this->assertSame('waitlisted', $r2->status);

        $service->cancelDiscussion($r1);
        $this->assertSame('cancelled', $r1->fresh()->status);
        $this->assertSame('confirmed', $r2->fresh()->status);

        // A new user now sees a full session without waitlist when the setting is off.
        Setting::put('booking_waitlist_enabled', '0', 'feature');
        $this->expectException(BookingException::class);
        $service->bookDiscussion($third, $session);
    }

    public function test_cancellation_is_blocked_inside_policy_window(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $session = $this->makeSession(['starts_at' => now()->addHours(2), 'ends_at' => now()->addHours(3), 'cancellation_hours' => 24]);
        $service = app(BookingService::class);
        $registration = $service->bookDiscussion($student, $session);

        $this->expectException(BookingException::class);
        $service->cancelDiscussion($registration);
    }

    public function test_paid_session_without_gateway_does_not_confirm(): void
    {
        config(['yazd.payment.gateway' => 'unconfigured']);
        $student = User::where('role', 'student')->firstOrFail();
        $session = $this->makeSession(['price' => 300000, 'capacity' => 5]);

        $this->actingAs($student)->post(route('bookings.discussion.store', $session->slug))->assertSessionHasErrors('booking');
        $this->assertDatabaseHas('discussion_registrations', ['discussion_session_id' => $session->id, 'user_id' => $student->id, 'status' => 'cancelled']);
        // A failed payment initialization must leave no payable order behind.
        $this->assertDatabaseHas('orders', ['user_id' => $student->id, 'status' => 'cancelled']);
    }

    public function test_class_booking_prevents_overlap_and_respects_capacity(): void
    {
        $service = app(BookingService::class);
        $student = User::where('role', 'student')->firstOrFail();
        $slot = ClassSlot::create([
            'teacher_id' => User::where('role', 'teacher')->firstOrFail()->id, 'title' => 'Overlap test', 'type' => 'group',
            'level' => 'B1', 'format' => 'online', 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(),
            'capacity' => 2, 'price' => 0, 'is_published' => true,
        ]);
        $slot2 = ClassSlot::create([
            'teacher_id' => $slot->teacher_id, 'title' => 'Overlap test 2', 'type' => 'group',
            'level' => 'B1', 'format' => 'online', 'starts_at' => $slot->starts_at->copy()->addMinutes(30), 'ends_at' => $slot->ends_at->copy()->addHour(),
            'capacity' => 2, 'price' => 0, 'is_published' => true,
        ]);

        $booking = $service->bookClass($student, $slot);
        $this->assertSame('confirmed', $booking->status);
        $this->assertSame(1, ClassBooking::where('class_slot_id', $slot->id)->count());

        try {
            $service->bookClass($student, $slot2);
            $this->fail('Overlapping booking should be rejected.');
        } catch (BookingException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_student_cannot_cancel_another_users_booking(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $other = User::factory()->create();
        $session = $this->makeSession();
        $registration = app(BookingService::class)->bookDiscussion($other, $session);

        $this->actingAs($student)->post(route('bookings.discussion.cancel', $registration))->assertForbidden();
    }

    public function test_bookings_page_renders(): void
    {
        $student = User::where('role', 'student')->firstOrFail();
        $this->actingAs($student)->get(route('bookings.index'))->assertOk();
    }
}
