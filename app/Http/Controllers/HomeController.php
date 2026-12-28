<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Course;
use App\Models\DiscussionSession;
use App\Models\Faq;
use App\Models\HomepageSection;
use App\Models\LearningResource;

class HomeController extends Controller
{
    public function index()
    {
        $sections = HomepageSection::query()->where('is_visible', true)->orderBy('position')->get()->keyBy('key');

        return view('home', [
            'sections' => $sections,
            'featuredCourses' => feature_enabled('courses')
                ? Course::published()->where('is_featured', true)->with(['teacher', 'category'])->withCount('enrollments as students_count')->latest()->limit(4)->get()
                : collect(),
            'latestCourses' => feature_enabled('courses')
                ? Course::published()->with('teacher')->withCount('enrollments as students_count')->latest()->limit(6)->get()
                : collect(),
            'resources' => feature_enabled('resources') ? LearningResource::published()->latest()->limit(3)->get() : collect(),
            'articles' => feature_enabled('blog') ? Article::published()->with(['author', 'category'])->latest('published_at')->limit(3)->get() : collect(),
            'upcomingSessions' => feature_enabled('discussion')
                ? DiscussionSession::upcoming()->with('teacher')->withCount(['registrations as confirmed_count' => fn ($q) => $q->whereIn('status', DiscussionSession::OCCUPYING_STATUSES)])->orderBy('starts_at')->limit(3)->get()
                : collect(),
            'faqs' => Faq::query()->where('is_published', true)->orderBy('position')->limit(6)->get(),
        ]);
    }
}
