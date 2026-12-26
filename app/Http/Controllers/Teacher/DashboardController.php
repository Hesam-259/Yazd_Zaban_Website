<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\DiscussionSession;
use App\Models\Submission;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $teacher = $request->user();
        $courseIds = $teacher->coursesTaught()->pluck('id');
        $sessionIds = $teacher->discussionSessions()->pluck('id');

        return view('teacher.dashboard', [
            'courses' => $teacher->coursesTaught()->withCount(['enrollments as students_count' => fn ($q) => $q->where('status', 'active')])->latest()->limit(5)->get(),
            'upcomingSessions' => DiscussionSession::query()->where('teacher_id', $teacher->id)->where('starts_at', '>=', now())->orderBy('starts_at')->limit(5)->get(),
            'pendingSubmissions' => Submission::query()->where('status', 'pending')->where(function ($q) use ($courseIds) {
                $q->whereIn('course_id', $courseIds)->orWhereNull('course_id');
            })->count(),
            'sessionCount' => $sessionIds->count(),
        ]);
    }
}
