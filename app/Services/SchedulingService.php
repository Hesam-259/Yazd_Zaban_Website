<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\TeacherAvailability;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Single place for scheduling conflict checks: teacher conflicts (class/discussion),
 * learner booking overlaps (class/discussion), and (for teacher self-booking) availability.
 * All write helpers keep the lock, check, and write in one transaction.
 */
class SchedulingService
{
    public function assertNoConflict(array $data, string $ignoreType, ?int $ignoreId = null, bool $enforceAvailability = false): void
    {
        DB::transaction(function () use ($data, $ignoreType, $ignoreId, $enforceAvailability) {
            $this->lockedConflictCheck($data, $ignoreType, $ignoreId, $enforceAvailability);
        });
    }

    /** Check conflicts for one learner across class bookings and discussion registrations. */
    public function assertNoLearnerOverlap(User $user, CarbonInterface|string $start, CarbonInterface|string $end, bool $lockUser = true): void
    {
        $startUtc = $start instanceof CarbonInterface ? $start->copy()->utc() : Carbon::parse((string) $start, 'UTC');
        $endUtc = $end instanceof CarbonInterface ? $end->copy()->utc() : Carbon::parse((string) $end, 'UTC');

        if ($lockUser) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
        }

        $classOverlap = ClassBooking::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ClassSlot::OCCUPYING_STATUSES)
            ->whereHas('slot', fn ($q) => $q->where('starts_at', '<', $endUtc)->where('ends_at', '>', $startUtc))
            ->exists();
        if ($classOverlap) {
            throw new RuntimeException(__('booking.overlap'));
        }

        $discussionOverlap = DiscussionRegistration::query()
            ->where('user_id', $user->id)
            ->whereIn('status', DiscussionSession::OCCUPYING_STATUSES)
            ->whereHas('session', fn ($q) => $q->where('starts_at', '<', $endUtc)->where('ends_at', '>', $startUtc))
            ->exists();
        if ($discussionOverlap) {
            throw new RuntimeException(__('booking.overlap'));
        }
    }

    private function lockedConflictCheck(array $data, string $ignoreType, ?int $ignoreId, bool $enforceAvailability): void
    {
        $teacherId = (int) ($data['teacher_id'] ?? 0);
        $start = $data['starts_at'] instanceof CarbonInterface ? $data['starts_at']->copy()->utc() : Carbon::parse((string) $data['starts_at'], 'UTC');
        $end = $data['ends_at'] instanceof CarbonInterface ? $data['ends_at']->copy()->utc() : Carbon::parse((string) $data['ends_at'], 'UTC');

        if ($start->gte($end)) {
            throw new RuntimeException(__('The end time must be later than the start time.'));
        }

        if ($teacherId <= 0) {
            return;
        }

        // Serialize concurrent scheduling operations for the same teacher.
        User::query()->whereKey($teacherId)->lockForUpdate()->first();

        // Only published, occupying records block a teacher calendar.
        $classConflict = ClassSlot::query()
            ->where('teacher_id', $teacherId)
            ->where('is_published', true)
            ->when($ignoreType === 'class' && $ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->exists();
        if ($classConflict) {
            throw new RuntimeException(__('This time overlaps another class for this teacher.'));
        }

        $discussionConflict = DiscussionSession::query()
            ->where('teacher_id', $teacherId)
            ->where('is_published', true)
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->when($ignoreType === 'discussion' && $ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->exists();
        if ($discussionConflict) {
            throw new RuntimeException(__('This time overlaps a discussion session for this teacher.'));
        }

        if ($enforceAvailability) {
            $this->assertWithinAvailability($teacherId, $start, $end);
        }
    }

    private function assertWithinAvailability(int $teacherId, CarbonInterface $startUtc, CarbonInterface $endUtc): void
    {
        $periods = TeacherAvailability::query()->where('teacher_id', $teacherId)->where('is_active', true)->get();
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
        return DB::transaction(function () use ($data, $enforceAvailability, $isTeacher) {
            $this->lockedConflictCheck($data, 'class', null, $enforceAvailability && $isTeacher);

            return ClassSlot::create($data);
        });
    }

    /** Update a class slot after checking conflicts and protecting existing bookings. */
    public function updateClassSlot(ClassSlot $slot, array $data, bool $isTeacher): ClassSlot
    {
        return DB::transaction(function () use ($slot, $data, $isTeacher) {
            // Global lock order: user/teacher rows first, then schedule row, then bookings.
            $originalTeacherId = (int) ClassSlot::query()->whereKey($slot->id)->value('teacher_id');
            $targetTeacherId = (int) ($data['teacher_id'] ?? $originalTeacherId);
            $teacherIds = array_values(array_unique(array_filter([$originalTeacherId, $targetTeacherId])));
            sort($teacherIds);
            foreach ($teacherIds as $teacherId) {
                User::query()->whereKey($teacherId)->lockForUpdate()->first();
            }
            $locked = ClassSlot::query()->lockForUpdate()->findOrFail($slot->id);
            $occupied = $locked->occupiedCount();

            if (isset($data['capacity']) && (int) $data['capacity'] < $occupied) {
                throw new RuntimeException(__('Capacity cannot be lower than the number of occupied seats.'));
            }
            $scheduleChanged = (int) ($data['teacher_id'] ?? $locked->teacher_id) !== (int) $locked->teacher_id
                || (isset($data['starts_at']) && (string) $data['starts_at'] !== (string) $locked->starts_at)
                || (isset($data['ends_at']) && (string) $data['ends_at'] !== (string) $locked->ends_at)
                || (array_key_exists('is_published', $data) && ! $data['is_published']);
            if ($occupied > 0 && $scheduleChanged) {
                throw new RuntimeException(__('This class has active bookings. You cannot move or unpublish it.'));
            }

            $this->lockedConflictCheck($data + [
                'teacher_id' => $locked->teacher_id,
                'starts_at' => $locked->starts_at,
                'ends_at' => $locked->ends_at,
            ], 'class', $locked->id, $isTeacher);

            $locked->update($data);

            return $locked->refresh();
        });
    }

    /** Create a discussion session after checking conflicts. */
    public function createDiscussionSession(array $data, bool $enforceAvailability = false, bool $isTeacher = false): DiscussionSession
    {
        return DB::transaction(function () use ($data, $enforceAvailability, $isTeacher) {
            if (! empty($data['teacher_id'])) {
                $this->lockedConflictCheck($data, 'discussion', null, $enforceAvailability && $isTeacher);
            }

            return DiscussionSession::create($data);
        });
    }

    /** Update a discussion session after checking conflicts and protecting existing registrations. */
    public function updateDiscussionSession(DiscussionSession $session, array $data, bool $enforceAvailability = false, bool $isTeacher = false): DiscussionSession
    {
        return DB::transaction(function () use ($session, $data, $enforceAvailability, $isTeacher) {
            // Global lock order: user/teacher rows first, then schedule row, then registrations.
            $originalTeacherId = (int) DiscussionSession::query()->whereKey($session->id)->value('teacher_id');
            $targetTeacherId = (int) ($data['teacher_id'] ?? $originalTeacherId);
            $teacherIds = array_values(array_unique(array_filter([$originalTeacherId, $targetTeacherId])));
            sort($teacherIds);
            foreach ($teacherIds as $teacherId) {
                User::query()->whereKey($teacherId)->lockForUpdate()->first();
            }
            $locked = DiscussionSession::query()->lockForUpdate()->findOrFail($session->id);
            $occupied = $locked->occupiedCount();

            if (isset($data['capacity']) && (int) $data['capacity'] < $occupied) {
                throw new RuntimeException(__('Capacity cannot be lower than the number of occupied seats.'));
            }
            $scheduleChanged = (int) ($data['teacher_id'] ?? $locked->teacher_id) !== (int) $locked->teacher_id
                || (isset($data['starts_at']) && (string) $data['starts_at'] !== (string) $locked->starts_at)
                || (isset($data['ends_at']) && (string) $data['ends_at'] !== (string) $locked->ends_at)
                || (array_key_exists('is_published', $data) && ! $data['is_published'])
                || (isset($data['status']) && in_array($data['status'], ['cancelled', 'completed'], true));
            if ($occupied > 0 && $scheduleChanged) {
                throw new RuntimeException(__('This session has active registrations. You cannot move, cancel or unpublish it.'));
            }

            if (! empty($data['teacher_id'] ?? $locked->teacher_id)) {
                $this->lockedConflictCheck($data + [
                    'teacher_id' => $locked->teacher_id,
                    'starts_at' => $locked->starts_at,
                    'ends_at' => $locked->ends_at,
                ], 'discussion', $locked->id, $enforceAvailability && $isTeacher);
            }

            $locked->update($data);

            return $locked->refresh();
        });
    }

    /** True when a class or discussion still has bookings/registrations that should not be erased. */
    public function itemHasBookingHistory(ClassSlot|DiscussionSession $item): bool
    {
        if ($item instanceof ClassSlot) {
            return $item->bookings()->exists();
        }

        return $item->registrations()->exists()
            || $item->records()->exists();
    }
}
