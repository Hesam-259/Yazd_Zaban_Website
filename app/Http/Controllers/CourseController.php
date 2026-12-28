<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Course;
use App\Models\LessonProgress;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\Payment\PaymentManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    public function __construct(private EnrollmentService $enrollments) {}

    public function index(Request $request)
    {
        if (! feature_enabled('courses')) {
            abort(404);
        }
        $query = Course::published()
            ->with(['teacher', 'category'])
            ->withCount(['enrollments as students_count' => fn ($q) => $q->where('status', 'active')])
            ->withAvg(['reviews as avg_rating' => fn ($q) => $q->where('status', 'approved')], 'rating');

        if ($q = trim((string) $request->input('q'))) {
            $query->where(function (Builder $b) use ($q) {
                $b->where('title', 'like', "%{$q}%")->orWhere('subtitle', 'like', "%{$q}%")->orWhere('description', 'like', "%{$q}%");
            });
        }
        if (in_array($request->input('level'), config('yazd.levels'), true)) {
            $query->where('level', $request->input('level'));
        }
        if ($category = $request->input('category')) {
            $query->whereHas('category', fn ($c) => $c->where('slug', $category));
        }
        if ($request->input('type') === 'free') {
            $query->where(fn ($b) => $b->where('price', 0)->orWhere('sale_price', 0));
        } elseif ($request->input('type') === 'paid') {
            $query->where(function ($b) {
                $b->where(function ($x) {
                    $x->where('price', '>', 0)->where(fn ($y) => $y->whereNull('sale_price')->orWhere('sale_price', '>', 0));
                });
            });
        }
        if ($teacher = $request->input('teacher')) {
            $query->whereHas('teacher', fn ($t) => $t->where('id', $teacher));
        }
        if (is_numeric($request->input('rating'))) {
            $min = (float) $request->input('rating');
            $query->whereHas('reviews', fn ($r) => $r->where('status', 'approved')->groupBy('course_id')->havingRaw('AVG(rating) >= ?', [$min]));
        }
        if (is_numeric($request->input('price_min'))) {
            $query->whereRaw('(CASE WHEN sale_price IS NOT NULL AND sale_price < price THEN sale_price ELSE price END) >= ?', [(int) $request->input('price_min')]);
        }
        if (is_numeric($request->input('price_max'))) {
            $query->whereRaw('(CASE WHEN sale_price IS NOT NULL AND sale_price < price THEN sale_price ELSE price END) <= ?', [(int) $request->input('price_max')]);
        }

        match ($request->input('sort')) {
            'popular' => $query->orderByDesc('students_count'),
            'price_asc' => $query->orderByRaw('CASE WHEN sale_price IS NOT NULL AND sale_price < price THEN sale_price ELSE price END asc'),
            'price_desc' => $query->orderByRaw('CASE WHEN sale_price IS NOT NULL AND sale_price < price THEN sale_price ELSE price END desc'),
            'rating' => $query->orderByDesc('avg_rating'),
            default => $query->latest(),
        };

        return view('courses.index', [
            'courses' => $query->paginate(9)->withQueryString(),
            'categories' => Category::query()->where('type', 'course')->orderBy('name_en')->get(),
            'teachers' => User::query()->where('role', 'teacher')->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function show(Request $request, string $slug)
    {
        if (! feature_enabled('courses')) {
            abort(404);
        }
        $course = Course::where('slug', $slug)
            ->with(['teacher', 'category', 'chapters.lessons', 'lessons'])
            ->withCount(['enrollments as students_count' => fn ($q) => $q->where('status', 'active')])
            ->firstOrFail();

        $user = $request->user();
        $hasAccess = $this->enrollments->hasAccess($user, $course);
        $canPreview = $user && ($user->isAdmin() || ($user->isTeacher() && (int) $course->teacher_id === (int) $user->id));
        // Archived courses are hidden from the public, but existing entitled users keep access.
        // Draft courses stay hidden from learners.
        abort_unless($course->isPublished() || $canPreview || ($course->status === 'archived' && $hasAccess), 404);
        $progressMap = $user
            ? LessonProgress::query()->where('user_id', $user->id)->where('course_id', $course->id)->get()->keyBy('lesson_id')
            : collect();

        return view('courses.show', [
            'course' => $course,
            'hasAccess' => $hasAccess,
            'progressMap' => $progressMap,
            'progress' => $hasAccess && $user ? $this->enrollments->progressSummary($user, $course) : null,
            'reviews' => $course->approvedReviews()->with('user')->latest()->limit(20)->get(),
            'rating' => $course->averageRating(),
            'reviewsCount' => $course->reviewsCount(),
            'related' => Course::published()->where('id', '!=', $course->id)->where('level', $course->level)->with('teacher')->latest()->limit(3)->get(),
            'exercises' => $course->exercises()->where('is_published', true)->orderBy('id')->get(),
            'paymentConfigured' => app(PaymentManager::class)->isConfigured(),
            'userReview' => $user ? $course->reviews()->where('user_id', $user->id)->first() : null,
            'isEnrolled' => $user ? $course->enrollments()->where('user_id', $user->id)->where('status', 'active')->exists() : false,
        ]);
    }
}
