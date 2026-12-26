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
            'featuredCourses' => Course::published()->where('is_featured', true)->with(['teacher', 'category'])->withCount('enrollments as students_count')->latest()->limit(4)->get(),
            'latestCourses' => Course::published()->with('teacher')->withCount('enrollments as students_count')->latest()->limit(6)->get(),
            'resources' => LearningResource::published()->latest()->limit(3)->get(),
            'articles' => Article::published()->with(['author', 'category'])->latest('published_at')->limit(3)->get(),
            'upcomingSessions' => DiscussionSession::upcoming()->with('teacher')->withCount(['registrations as confirmed_count' => fn ($q) => $q->where('status', 'confirmed')])->orderBy('starts_at')->limit(3)->get(),
            'faqs' => Faq::query()->where('is_published', true)->orderBy('position')->limit(6)->get(),
        ]);
    }
}
