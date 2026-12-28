<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\ClassSlot;
use App\Models\DiscussionSession;
use App\Models\Order;
use App\Models\TeacherAvailability;
use App\Services\AuditService;
use App\Services\SchedulingService;
use Illuminate\Http\Request;
use RuntimeException;

class ScheduleController extends Controller
{
    public function __construct(private SchedulingService $scheduling) {}

    public function index(Request $request)
    {
        $teacher = $request->user();

        return view('teacher.schedule', [
            'sessions' => DiscussionSession::query()->where('teacher_id', $teacher->id)->where('starts_at', '>=', now()->subDay())->orderBy('starts_at')->get(),
            'slots' => ClassSlot::query()->where('teacher_id', $teacher->id)->where('starts_at', '>=', now()->subDay())->withCount('bookings')->orderBy('starts_at')->get(),
            'availabilities' => $teacher->hasMany(TeacherAvailability::class, 'teacher_id')->orderBy('weekday')->orderBy('start_time')->get(),
        ]);
    }

    public function storeAvailability(Request $request)
    {
        $data = $request->validate([
            'weekday' => ['required', 'integer', 'min:0', 'max:6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
        ]);
        $teacher = $request->user();
        // Prevent overlapping availability periods on the same weekday.
        $overlap = TeacherAvailability::query()
            ->where('teacher_id', $teacher->id)
            ->where('weekday', $data['weekday'])
            ->where('start_time', '<', $data['end_time'])
            ->where('end_time', '>', $data['start_time'])
            ->exists();
        if ($overlap) {
            return back()->withInput()->withErrors(['start_time' => __('This period overlaps another availability period.')]);
        }
        TeacherAvailability::create($data + ['teacher_id' => $teacher->id, 'is_active' => true]);
        AuditService::log('teacher.availability.create', null, $data);

        return back()->with('status', __('Saved.'));
    }

    public function destroyAvailability(Request $request, TeacherAvailability $availability)
    {
        abort_unless($availability->teacher_id === $request->user()->id, 403);
        $availability->delete();
        AuditService::log('teacher.availability.delete', null, ['id' => $availability->id]);

        return back()->with('status', __('Saved.'));
    }

    public function storeSlot(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'type' => ['required', 'in:private,group'],
            'level' => ['nullable', 'in:'.implode(',', config('yazd.levels'))],
            'format' => ['required', 'in:online,in_person'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
            'price' => ['required', 'integer', 'min:0'],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_url' => ['nullable', 'url:http,https', 'max:500'],
        ]);
        // Form input is in the site timezone; store UTC.
        $data['starts_at'] = local_to_utc($data['starts_at']);
        $data['ends_at'] = local_to_utc($data['ends_at']);
        if ($data['ends_at'] <= $data['starts_at']) {
            return back()->withInput()->withErrors(['ends_at' => __('The end time must be later than the start time.')]);
        }
        if ($data['starts_at'] <= now()->utc()->format('Y-m-d H:i:s')) {
            return back()->withInput()->withErrors(['starts_at' => __('The start time must be in the future.')]);
        }
        try {
            $slot = $this->scheduling->createClassSlot(
                $data + ['teacher_id' => $request->user()->id, 'is_published' => true],
                true,
                true,
            );
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['starts_at' => $e->getMessage()]);
        }
        AuditService::log('teacher.slot.create', $slot, ['starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at']]);

        return back()->with('status', __('Saved.'));
    }

    public function destroySlot(Request $request, ClassSlot $slot)
    {
        abort_unless($slot->teacher_id === $request->user()->id, 403);
        if ($slot->bookings()->exists()) {
            return back()->withErrors(['slot' => __('This class has booking history and cannot be deleted.')]);
        }
        if (Order::query()->where('orderable_type', ClassSlot::class)->where('orderable_id', $slot->id)->exists()) {
            return back()->withErrors(['slot' => __('This class has payment history and cannot be deleted.')]);
        }
        $slot->delete();
        AuditService::log('teacher.slot.delete', $slot, ['id' => $slot->id]);

        return back()->with('status', __('Saved.'));
    }
}
