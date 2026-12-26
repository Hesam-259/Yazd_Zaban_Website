<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Category;
use Illuminate\Http\Request;

class BlogController extends Controller
{
    public function index(Request $request)
    {
        if (! feature_enabled('blog')) {
            abort(404);
        }
        $query = Article::published()->with(['author', 'category'])->withCount(['comments as approved_comments_count' => fn ($q) => $q->where('status', 'approved')]);
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($b) => $b->where('title', 'like', "%{$q}%")->orWhere('excerpt', 'like', "%{$q}%")->orWhere('body', 'like', "%{$q}%"));
        }
        if ($category = $request->input('category')) {
            $query->whereHas('category', fn ($c) => $c->where('slug', $category));
        }
        if ($tag = trim((string) $request->input('tag'))) {
            $query->where('tags', 'like', "%{$tag}%");
        }

        return view('blog.index', [
            'articles' => $query->orderByDesc('published_at')->paginate(9)->withQueryString(),
            'categories' => Category::query()->where('type', 'blog')->orderBy('name_en')->get(),
            'featured' => Article::published()->where('is_featured', true)->with('author')->latest('published_at')->first(),
        ]);
    }

    public function show(string $slug)
    {
        if (! feature_enabled('blog')) {
            abort(404);
        }
        $article = Article::published()->where('slug', $slug)->with(['author', 'category'])->firstOrFail();

        return view('blog.show', [
            'article' => $article,
            'comments' => $article->approvedComments()->with('user')->get(),
            'related' => Article::published()->where('id', '!=', $article->id)->with('author')->latest('published_at')->limit(3)->get(),
        ]);
    }
}
