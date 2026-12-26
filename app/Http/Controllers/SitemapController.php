<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Course;
use App\Models\DiscussionSession;
use App\Models\LearningResource;
use App\Models\Page;

class SitemapController extends Controller
{
    public function index()
    {
        $urls = collect();
        foreach (['home', 'courses.index', 'resources.index', 'blog.index', 'discussion.index', 'classes.index', 'placement.index', 'community.index', 'about', 'contact', 'faq', 'certificates.verify'] as $name) {
            try {
                $urls->push(['loc' => route($name), 'lastmod' => now()->toAtomString(), 'priority' => '0.8']);
            } catch (\Throwable) {
            }
        }
        Course::published()->get()->each(fn ($c) => $urls->push(['loc' => route('courses.show', $c->slug), 'lastmod' => $c->updated_at->toAtomString(), 'priority' => '0.7']));
        Article::published()->get()->each(fn ($a) => $urls->push(['loc' => route('blog.show', $a->slug), 'lastmod' => $a->updated_at->toAtomString(), 'priority' => '0.6']));
        LearningResource::published()->get()->each(fn ($r) => $urls->push(['loc' => route('resources.show', $r->slug), 'lastmod' => $r->updated_at->toAtomString(), 'priority' => '0.5']));
        DiscussionSession::upcoming()->get()->each(fn ($s) => $urls->push(['loc' => route('discussion.show', $s->slug), 'lastmod' => $s->updated_at->toAtomString(), 'priority' => '0.6']));
        Page::where('is_published', true)->get()->each(fn ($p) => $urls->push(['loc' => route('pages.show', $p->slug), 'lastmod' => $p->updated_at->toAtomString(), 'priority' => '0.4']));

        return response()->view('sitemap', ['urls' => $urls])->header('Content-Type', 'application/xml');
    }
}
