<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\ClassBooking;
use App\Models\ClassSlot;
use App\Models\Conversation;
use App\Models\Course;
use App\Models\DiscussionRegistration;
use App\Models\DiscussionSession;
use App\Models\Message;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

class MessageController extends Controller
{
    public function __construct(private NotificationService $notifications) {}

    public function index(Request $request)
    {
        if (! feature_enabled('messaging')) {
            abort(404);
        }
        $userId = $request->user()->id;
        $conversations = Conversation::query()
            ->where(fn ($q) => $q->where('student_id', $userId)->orWhere('teacher_id', $userId))
            ->with(['student', 'teacher', 'latestMessage'])
            ->withCount(['messages as unread_count' => fn ($q) => $q->where('sender_id', '!=', $userId)->whereNull('read_at')])
            ->orderByDesc('last_message_at')
            ->paginate(15);
        $teachers = $request->user()->isStudent() ? $this->allowedTeachersForStudent($request->user()) : collect();

        return view('messages.index', ['conversations' => $conversations, 'teachers' => $teachers]);
    }

    public function show(Request $request, Conversation $conversation)
    {
        if (! feature_enabled('messaging')) {
            abort(404);
        }
        abort_unless($conversation->involves($request->user()->id) || $request->user()->isAdmin(), 403);
        // Default to the newest page so opening a conversation shows the latest messages.
        // Only unread messages displayed on the current page are marked as read.
        $perPage = 30;
        $total = $conversation->messages()->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = $request->filled('page') ? (int) $request->query('page') : $lastPage;
        $page = min($lastPage, max(1, $page));
        $messages = $conversation->messages()->with('sender')
            ->orderBy('created_at')->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page)
            ->withQueryString();
        $visibleIds = $messages->getCollection()->pluck('id')->all();
        if ($visibleIds !== []) {
            $conversation->messages()
                ->whereIn('id', $visibleIds)
                ->where('sender_id', '!=', $request->user()->id)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
        }

        return view('messages.show', [
            'conversation' => $conversation->load(['student', 'teacher']),
            'messages' => $messages,
        ]);
    }

    public function start(Request $request)
    {
        if (! feature_enabled('messaging')) {
            abort(404);
        }
        $data = $request->validate([
            'teacher_id' => ['required', 'integer', 'exists:users,id'],
            'subject' => ['nullable', 'string', 'max:150'],
            'body' => ['nullable', 'string', 'max:5000'],
        ]);
        $user = $request->user();
        abort_unless($user->isStudent(), 403);
        $teacher = User::query()->where('id', $data['teacher_id'])->where('role', 'teacher')->where('is_active', true)->firstOrFail();
        abort_unless($this->studentMayMessage($user, $teacher), 403);

        try {
            $conversation = Conversation::query()->firstOrCreate(
                ['student_id' => $user->id, 'teacher_id' => $teacher->id],
                ['subject' => $data['subject'] ?? null],
            );
        } catch (QueryException) {
            $conversation = Conversation::query()->where('student_id', $user->id)->where('teacher_id', $teacher->id)->firstOrFail();
        }
        if (! empty($data['body'])) {
            $this->postMessage($conversation, $user, $data['body']);
        }

        return redirect()->route('messages.show', $conversation)->with('status', __('Saved.'));
    }

    public function store(Request $request, Conversation $conversation)
    {
        if (! feature_enabled('messaging')) {
            abort(404);
        }
        abort_unless($conversation->involves($request->user()->id), 403);
        $teacher = $conversation->teacher;
        abort_unless($teacher && $teacher->is_active && $teacher->isTeacher(), 403);
        if ($request->user()->isStudent()) {
            abort_unless($this->studentMayMessage($request->user(), $teacher), 403);
        }
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        $this->postMessage($conversation, $request->user(), $data['body']);

        return redirect()->route('messages.show', $conversation);
    }

    private function postMessage(Conversation $conversation, User $sender, string $body): void
    {
        $message = Message::create(['conversation_id' => $conversation->id, 'sender_id' => $sender->id, 'body' => $body]);
        $conversation->update(['last_message_at' => $message->created_at]);
        $other = $conversation->otherParty($sender->id);
        $this->notifications->send($other, __('notifications.message_title'), __('notifications.message_body', ['sender' => $sender->name]), route('messages.show', $conversation));
    }

    /** Students may contact teachers of courses they are enrolled in or sessions/classes they booked. */
    private function studentMayMessage(User $student, User $teacher): bool
    {
        $courseIds = Course::query()->where('teacher_id', $teacher->id)->pluck('id');
        if ($student->enrollments()->whereIn('course_id', $courseIds)->where('status', 'active')->exists()) {
            return true;
        }
        if (DiscussionRegistration::query()->where('user_id', $student->id)->whereIn('status', ['confirmed', 'pending_payment'])->whereHas('session', fn ($q) => $q->where('teacher_id', $teacher->id))->exists()) {
            return true;
        }

        return ClassBooking::query()->where('user_id', $student->id)->whereIn('status', ['confirmed', 'pending_payment'])->whereHas('slot', fn ($q) => $q->where('teacher_id', $teacher->id))->exists();
    }

    private function allowedTeachersForStudent(User $student)
    {
        $courseTeacherIds = Course::query()->whereIn('id', $student->enrollments()->where('status', 'active')->pluck('course_id'))->pluck('teacher_id');
        $sessionTeacherIds = DiscussionSession::query()->whereIn('id', DiscussionRegistration::query()->where('user_id', $student->id)->whereIn('status', ['confirmed', 'pending_payment'])->pluck('discussion_session_id'))->pluck('teacher_id');
        $slotTeacherIds = ClassSlot::query()->whereIn('id', ClassBooking::query()->where('user_id', $student->id)->whereIn('status', ['confirmed', 'pending_payment'])->pluck('class_slot_id'))->pluck('teacher_id');

        return User::query()->whereIn('id', $courseTeacherIds->merge($sessionTeacherIds)->merge($slotTeacherIds)->filter()->unique())->where('role', 'teacher')->where('is_active', true)->get();
    }
}
