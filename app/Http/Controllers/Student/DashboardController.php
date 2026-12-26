<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\ClassBooking;
use App\Models\DiscussionRegistration;
use App\Models\Enrollment;
use App\Models\ExerciseAttempt;
use App\Models\LessonProgress;
use App\Models\SessionRecord;
use App\Models\Submission;
use App\Models\UserVocabulary;
use App\Models\VocabularyReview;
use App\Services\EnrollmentService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(private EnrollmentService $enrollments) {}

    public function index(Request $request)
    {
        $user = $request->user();
        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }
        if ($user->isTeacher()) {
            return redirect()->route('teacher.dashboard');
        }
        $enrollments = Enrollment::query()->where('user_id', $user->id)->where('status', 'active')->with('course.teacher')->latest('enrolled_at')->get();
        foreach ($enrollments as $enrollment) {
            $enrollment->setAttribute('summary', $this->enrollments->progressSummary($user, $enrollment->course));
        }
        $attempts = ExerciseAttempt::query()->where('user_id', $user->id)->with('exercise')->latest()->limit(5)->get();
        $studySeconds = (int) LessonProgress::query()->where('user_id', $user->id)->sum('watched_seconds');
        $dueVocabulary = UserVocabulary::query()->where('user_id', $user->id)->where('due_at', '<=', now())->count();

        // Streak is computed only from recorded activity dates.
        $days = collect();
        VocabularyReview::query()->where('user_id', $user->id)->pluck('reviewed_at')->each(fn ($d) => $days->push(Carbon::parse($d)->setTimezone(site_setting('timezone', 'Asia/Tehran'))->toDateString()));
        LessonProgress::query()->where('user_id', $user->id)->whereNotNull('completed_at')->pluck('completed_at')->each(fn ($d) => $days->push(Carbon::parse($d)->setTimezone(site_setting('timezone', 'Asia/Tehran'))->toDateString()));
        $days = $days->unique()->sort()->values();
        $streak = 0;
        $cursor = now()->setTimezone(site_setting('timezone', 'Asia/Tehran'))->startOfDay();
        if (! $days->contains($cursor->toDateString())) {
            $cursor->subDay();
        }
        while ($days->contains($cursor->toDateString())) {
            $streak++;
            $cursor->subDay();
        }

        // Strengths and weaknesses from graded attempts by exercise type.
        $byType = ExerciseAttempt::query()->where('user_id', $user->id)->whereNotNull('score')->where('max_score', '>', 0)
            ->with('exercise')->get()
            ->groupBy(fn ($a) => $a->exercise?->type ?? 'other')
            ->map(fn ($group) => round($group->avg(fn ($a) => $a->score / max(1, $a->max_score) * 100), 1))
            ->sortDesc();

        return view('student.dashboard', [
            'enrollments' => $enrollments,
            'upcomingSessions' => DiscussionRegistration::query()->where('user_id', $user->id)->whereIn('status', ['confirmed', 'pending_payment', 'waitlisted'])->whereHas('session', fn ($q) => $q->where('starts_at', '>=', now()))->with('session.teacher')->get(),
            'upcomingClasses' => ClassBooking::query()->where('user_id', $user->id)->whereIn('status', ['confirmed', 'pending_payment'])->whereHas('slot', fn ($q) => $q->where('starts_at', '>=', now()))->with('slot.teacher')->get(),
            'attempts' => $attempts,
            'dueVocabulary' => $dueVocabulary,
            'submissions' => Submission::query()->where('user_id', $user->id)->with('exercise')->latest()->limit(5)->get(),
            'feedbacks' => SessionRecord::query()->where('user_id', $user->id)->whereNotNull('public_feedback')->with('session')->latest()->limit(5)->get(),
            'certificates' => Certificate::query()->where('user_id', $user->id)->with('course')->latest()->get(),
            'notifications' => $user->notifications()->latest()->limit(6)->get(),
            'studySeconds' => $studySeconds,
            'streak' => $streak,
            'strengths' => $byType,
        ]);
    }
}
