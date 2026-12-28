<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Exercise;
use App\Models\SessionRecord;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    public function index(Request $request)
    {
        return view('teacher.sessions', [
            'sessions' => DiscussionSession::query()->where('teacher_id', $request->user()->id)->withCount(['registrations as confirmed_count' => fn ($q) => $q->whereIn('status', DiscussionSession::OCCUPYING_STATUSES)])->orderByDesc('starts_at')->paginate(15),
        ]);
    }

    public function show(Request $request, DiscussionSession $session)
    {
        abort_unless($session->teacher_id === $request->user()->id || $request->user()->isAdmin(), 403);
        $registrations = DiscussionRegistration::query()->where('discussion_session_id', $session->id)->whereIn('status', ['confirmed', 'attended'])->with('user')->get();
        $records = SessionRecord::query()->where('discussion_session_id', $session->id)->get()->keyBy('user_id');
        $exercises = Exercise::query()->where('is_published', true)->where(function ($q) use ($session) {
            $q->where('level', $session->level)->orWhereNull('course_id');
        })->limit(50)->get();

        return view('teacher.session', ['session' => $session, 'registrations' => $registrations, 'records' => $records, 'exercises' => $exercises]);
    }

    public function updateRecord(Request $request, DiscussionSession $session)
    {
        abort_unless($session->teacher_id === $request->user()->id || $request->user()->isAdmin(), 403);
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'attendance' => ['required', 'in:present,absent,late'],
            'summary' => ['nullable', 'string', 'max:3000'],
            'public_feedback' => ['nullable', 'string', 'max:3000'],
            'common_mistakes' => ['nullable', 'string', 'max:3000'],
            'follow_up_exercise_id' => ['nullable', 'integer', 'exists:exercises,id'],
            'private_notes' => ['nullable', 'string', 'max:3000'],
        ]);
        $registered = DiscussionRegistration::query()->where('discussion_session_id', $session->id)->where('user_id', $data['user_id'])->whereIn('status', ['confirmed', 'attended'])->exists();
        abort_unless($registered, 422, 'This user is not registered for the session.');

        $record = SessionRecord::query()->updateOrCreate(
            ['discussion_session_id' => $session->id, 'user_id' => $data['user_id']],
            [
                'teacher_id' => $request->user()->id,
                'attendance' => $data['attendance'],
                'summary' => $data['summary'] ?? null,
                'public_feedback' => $data['public_feedback'] ?? null,
                'common_mistakes' => $data['common_mistakes'] ?? null,
                'follow_up_exercise_id' => $data['follow_up_exercise_id'] ?? null,
                'private_notes' => $data['private_notes'] ?? null,
            ],
        );
        if ($record->user_id) {
            $student = User::find($record->user_id);
            if ($student && $record->public_feedback) {
                app(NotificationService::class)->send($student, __('notifications.feedback_title'), __('notifications.feedback_body', ['item' => $session->title]), route('dashboard'));
            }
        }

        return back()->with('status', __('Saved.'));
    }
}
