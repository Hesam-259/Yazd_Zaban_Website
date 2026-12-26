<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\ClassSlot;
use App\Models\DiscussionSession;
use App\Models\TeacherAvailability;
use Illuminate\Http\Request;

class ScheduleController extends Controller
{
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
        $request->user()->hasMany(TeacherAvailability::class, 'teacher_id')->create($data);

        return back()->with('status', __('Saved.'));
    }

    public function destroyAvailability(Request $request, TeacherAvailability $availability)
    {
        abort_unless($availability->teacher_id === $request->user()->id, 403);
        $availability->delete();

        return back()->with('status', __('Saved.'));
    }

    public function storeSlot(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'type' => ['required', 'in:private,group'],
            'level' => ['nullable', 'in:'.implode(',', config('yazd.levels'))],
            'format' => ['required', 'in:online,in_person'],
            'starts_at' => ['required', 'date', 'after:now'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
            'price' => ['required', 'integer', 'min:0'],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_url' => ['nullable', 'url', 'max:500'],
        ]);
        // Prevent overlapping slots for the same teacher.
        $overlap = ClassSlot::query()->where('teacher_id', $request->user()->id)
            ->where('starts_at', '<', $data['ends_at'])->where('ends_at', '>', $data['starts_at'])->exists();
        if ($overlap) {
            return back()->withInput()->withErrors(['starts_at' => __('This time overlaps another class.')]);
        }
        ClassSlot::create($data + ['teacher_id' => $request->user()->id, 'is_published' => true]);

        return back()->with('status', __('Saved.'));
    }

    public function destroySlot(Request $request, ClassSlot $slot)
    {
        abort_unless($slot->teacher_id === $request->user()->id, 403);
        if ($slot->bookings()->whereIn('status', ['confirmed', 'pending_payment'])->exists()) {
            return back()->withErrors(['slot' => __('This class has active bookings and cannot be deleted.')]);
        }
        $slot->delete();

        return back()->with('status', __('Saved.'));
    }
}
