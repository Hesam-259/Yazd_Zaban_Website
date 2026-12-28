<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\ArticleComment;
use Illuminate\Http\Request;

class BlogInteractionController extends Controller
{
    public function comment(Request $request, string $slug)
    {
        abort_unless(feature_enabled('blog'), 404);
        $article = Article::published()->where('slug', $slug)->firstOrFail();
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']]);
        ArticleComment::create([
            'article_id' => $article->id,
            'user_id' => $request->user()->id,
            'body' => $data['body'],
            'status' => 'pending',
        ]);

        return back()->with('status', __('Your comment is waiting for review.'));
    }
}
