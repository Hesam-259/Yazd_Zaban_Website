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
        $routes = [
            ['home', null], ['about', null], ['contact', null], ['faq', null], ['certificates.verify', 'certificates'],
            ['courses.index', 'courses'], ['resources.index', 'resources'], ['blog.index', 'blog'],
            ['discussion.index', 'discussion'], ['classes.index', 'classes'], ['placement.index', 'placement'],
            ['community.index', 'community'],
        ];
        foreach ($routes as [$name, $feature]) {
            if ($feature && ! feature_enabled($feature)) {
                continue;
            }
            try {
                $urls->push(['loc' => route($name), 'lastmod' => now()->toAtomString(), 'priority' => '0.8']);
            } catch (\Throwable) {
            }
        }

        if (feature_enabled('courses')) {
            Course::published()->get()->each(fn ($c) => $urls->push(['loc' => route('courses.show', $c->slug), 'lastmod' => $c->updated_at->toAtomString(), 'priority' => '0.7']));
        }
        if (feature_enabled('blog')) {
            Article::published()->get()->each(fn ($a) => $urls->push(['loc' => route('blog.show', $a->slug), 'lastmod' => $a->updated_at->toAtomString(), 'priority' => '0.6']));
        }
        if (feature_enabled('resources')) {
            LearningResource::published()->get()->each(fn ($r) => $urls->push(['loc' => route('resources.show', $r->slug), 'lastmod' => $r->updated_at->toAtomString(), 'priority' => '0.5']));
        }
        if (feature_enabled('discussion')) {
            DiscussionSession::upcoming()->get()->each(fn ($s) => $urls->push(['loc' => route('discussion.show', $s->slug), 'lastmod' => $s->updated_at->toAtomString(), 'priority' => '0.6']));
        }
        Page::where('is_published', true)->get()->each(fn ($p) => $urls->push(['loc' => route('pages.show', $p->slug), 'lastmod' => $p->updated_at->toAtomString(), 'priority' => '0.4']));

        return response()->view('sitemap', ['urls' => $urls])->header('Content-Type', 'application/xml');
    }
}
