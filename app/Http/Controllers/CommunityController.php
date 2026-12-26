<?php

namespace App\Http\Controllers;

use App\Models\ArticleComment;
use App\Models\CommunityPost;
use App\Models\CommunityReply;
use App\Models\Message;
use App\Models\Report;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CommunityController extends Controller
{
    public function index(Request $request)
    {
        if (! feature_enabled('community')) {
            abort(404);
        }
        $query = CommunityPost::published()->with('user');
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($b) => $b->where('title', 'like', "%{$q}%")->orWhere('body', 'like', "%{$q}%"));
        }
        if (in_array($request->input('category'), CommunityPost::CATEGORIES, true)) {
            $query->where('category', $request->input('category'));
        }
        if (in_array($request->input('type'), ['discussion', 'question'], true)) {
            $query->where('type', $request->input('type'));
        }
        $sort = $request->input('sort') === 'popular' ? 'replies_count' : 'created_at';

        return view('community.index', [
            'posts' => $query->orderByDesc($sort)->paginate(12)->withQueryString(),
            'categories' => CommunityPost::CATEGORIES,
        ]);
    }

    public function show(string $slug)
    {
        if (! feature_enabled('community')) {
            abort(404);
        }
        $post = CommunityPost::published()->where('slug', $slug)->with('user')->firstOrFail();
        $replies = $post->visibleReplies()->with('user')->get();

        return view('community.show', ['post' => $post, 'replies' => $replies]);
    }

    public function store(Request $request)
    {
        if (! feature_enabled('community')) {
            abort(404);
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:10000'],
            'category' => ['required', 'in:'.implode(',', CommunityPost::CATEGORIES)],
            'type' => ['required', 'in:discussion,question'],
        ]);
        $base = Str::slug($data['title']) ?: 'post';
        $slug = $base;
        while (CommunityPost::where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(5));
        }
        $post = CommunityPost::create([
            'user_id' => $request->user()->id,
            'title' => $data['title'],
            'slug' => $slug,
            'body' => $data['body'],
            'category' => $data['category'],
            'type' => $data['type'],
            'status' => 'published',
        ]);
        AuditService::log('community.post.create', $post);

        return redirect()->route('community.show', $post->slug)->with('status', __('Saved.'));
    }

    public function reply(Request $request, string $slug)
    {
        if (! feature_enabled('community')) {
            abort(404);
        }
        $post = CommunityPost::published()->where('slug', $slug)->firstOrFail();
        $data = $request->validate(['body' => ['required', 'string', 'max:5000'], 'parent_id' => ['nullable', 'integer']]);
        $parentId = null;
        if (! empty($data['parent_id'])) {
            $parent = CommunityReply::query()->where('post_id', $post->id)->find($data['parent_id']);
            $parentId = $parent?->id;
        }
        CommunityReply::create([
            'post_id' => $post->id,
            'user_id' => $request->user()->id,
            'parent_id' => $parentId,
            'body' => $data['body'],
            'status' => 'published',
        ]);
        $post->increment('replies_count');

        return redirect()->route('community.show', $post->slug)->with('status', __('Saved.'));
    }

    public function markAnswer(Request $request, string $slug, CommunityReply $reply)
    {
        $post = CommunityPost::published()->where('slug', $slug)->firstOrFail();
        abort_if($reply->post_id !== $post->id, 404);
        $user = $request->user();
        if (! ($post->user_id === $user->id || $user->hasRole('teacher', 'admin'))) {
            abort(403);
        }
        $post->replies()->update(['is_answer' => false]);
        $reply->update(['is_answer' => true]);

        return back()->with('status', __('Saved.'));
    }

    public function report(Request $request)
    {
        $data = $request->validate([
            'reportable_type' => ['required', 'in:post,reply,comment,message'],
            'reportable_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:120'],
            'details' => ['nullable', 'string', 'max:1000'],
        ]);
        $map = [
            'post' => CommunityPost::class,
            'reply' => CommunityReply::class,
            'comment' => ArticleComment::class,
            'message' => Message::class,
        ];
        $class = $map[$data['reportable_type']];
        if (! $class::query()->whereKey($data['reportable_id'])->exists()) {
            abort(404);
        }
        Report::create([
            'reporter_id' => $request->user()?->id,
            'reportable_type' => $class,
            'reportable_id' => $data['reportable_id'],
            'reason' => $data['reason'],
            'details' => $data['details'] ?? null,
            'status' => 'open',
        ]);

        return back()->with('status', __('Reported. Thank you.'));
    }
}
