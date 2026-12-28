<?php

namespace App\Services;

use App\Models\ClassSlot;
use App\Models\DiscussionSession;
use App\Models\TeacherAvailability;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Single place for scheduling conflict checks: class vs class, discussion vs discussion,
 * class vs discussion, and (for teacher self-booking) teacher availability.
 */
class SchedulingService
{
    /**
     * @param  array{teacher_id:int, starts_at:string|CarbonInterface, ends_at:string|CarbonInterface}  $data
     * @param  string  $ignoreType  'class' | 'discussion'
     * @param  bool  $enforceAvailability  true for teacher self-booking, false for admin overrides
     */
    public function assertNoConflict(array $data, string $ignoreType, ?int $ignoreId = null, bool $enforceAvailability = false): void
    {
        $teacherId = (int) $data['teacher_id'];
        $start = $data['starts_at'] instanceof CarbonInterface ? $data['starts_at']->utc() : Carbon::parse((string) $data['starts_at'], 'UTC');
        $end = $data['ends_at'] instanceof CarbonInterface ? $data['ends_at']->utc() : Carbon::parse((string) $data['ends_at'], 'UTC');

        if ($start->gte($end)) {
            throw new RuntimeException(__('The end time must be later than the start time.'));
        }

        DB::transaction(function () use ($teacherId, $start, $end, $ignoreType, $ignoreId, $enforceAvailability) {
            // Serialize concurrent scheduling operations for the same teacher.
            User::query()->whereKey($teacherId)->lockForUpdate()->first();

            $classConflict = ClassSlot::query()
                ->where('teacher_id', $teacherId)
                ->when($ignoreType === 'class' && $ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
                ->exists();
            if ($classConflict) {
                throw new RuntimeException(__('This time overlaps another class for this teacher.'));
            }

            $discussionConflict = DiscussionSession::query()
                ->where('teacher_id', $teacherId)
                ->when($ignoreType === 'discussion' && $ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
                ->exists();
            if ($discussionConflict) {
                throw new RuntimeException(__('This time overlaps a discussion session for this teacher.'));
            }

            if ($enforceAvailability) {
                $this->assertWithinAvailability($teacherId, $start, $end);
            }
        });
    }

    private function assertWithinAvailability(int $teacherId, CarbonInterface $startUtc, CarbonInterface $endUtc): void
    {
        $periods = TeacherAvailability::query()->where('teacher_id', $teacherId)->get();
        if ($periods->isEmpty()) {
            return; // No availability configured: no restriction beyond conflicts.
        }

        $tz = (string) site_setting('timezone', 'Asia/Tehran');
        $startLocal = $startUtc->copy()->setTimezone($tz);
        $endLocal = $endUtc->copy()->setTimezone($tz);
        $weekday = (int) $startLocal->dayOfWeek; // 0 = Sunday

        $ok = $periods->contains(function ($p) use ($weekday, $startLocal, $endLocal) {
            if ((int) $p->weekday !== $weekday) {
                return false;
            }

            return $startLocal->format('H:i:s') >= $this->normalizeTime($p->start_time)
                && $endLocal->format('H:i:s') <= $this->normalizeTime($p->end_time)
                && $endLocal->isSameDay($startLocal);
        });

        if (! $ok) {
            throw new RuntimeException(__('This time is outside the teacher availability.'));
        }
    }

    private function normalizeTime(?string $time): string
    {
        $time = (string) $time;

        return strlen($time) === 5 ? $time.':00' : $time;
    }

    /** Create a class slot after checking conflicts. Admin operations skip availability checks. */
    public function createClassSlot(array $data, bool $enforceAvailability, bool $isTeacher): ClassSlot
    {
        $this->assertNoConflict($data, 'class', null, $enforceAvailability && $isTeacher);

        return ClassSlot::create($data);
    }

    /** Update a class slot after checking conflicts. */
    public function updateClassSlot(ClassSlot $slot, array $data, bool $isTeacher): ClassSlot
    {
        $this->assertNoConflict($data, 'class', $slot->id, $isTeacher);
        $slot->update($data);

        return $slot;
    }

    /** Create a discussion session after checking conflicts. Admin operations skip availability checks. */
    public function createDiscussionSession(array $data): DiscussionSession
    {
        if (! empty($data['teacher_id'])) {
            $this->assertNoConflict($data, 'discussion');
        }

        return DiscussionSession::create($data);
    }

    /** Update a discussion session after checking conflicts. */
    public function updateDiscussionSession(DiscussionSession $session, array $data): DiscussionSession
    {
        if (! empty($data['teacher_id'])) {
            $this->assertNoConflict($data, 'discussion', $session->id);
        }
        $session->update($data);

        return $session;
    }
}
