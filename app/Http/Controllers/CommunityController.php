<?php

namespace App\Http\Controllers;

use App\Models\ArticleComment;
use App\Models\CommunityPost;
use App\Models\CommunityReply;
use App\Models\Message;
use App\Models\Report;
use App\Services\AuditService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
        $replies = $post->visibleReplies()->with('user')->paginate(30)->withQueryString();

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
        $requireApproval = filter_var(site_setting('community_require_approval', config('yazd.public_defaults.community_require_approval', '1')), FILTER_VALIDATE_BOOL);
        $post = null;
        for ($attempt = 0; $attempt < 5 && ! $post; $attempt++) {
            $slug = $attempt === 0 ? $base : $base.'-'.Str::lower(Str::random(5));
            if ($attempt === 0 && CommunityPost::where('slug', $slug)->exists()) {
                $slug = $base.'-'.Str::lower(Str::random(5));
            }
            try {
                $post = CommunityPost::create([
                    'user_id' => $request->user()->id,
                    'title' => $data['title'],
                    'slug' => $slug,
                    'body' => $data['body'],
                    'category' => $data['category'],
                    'type' => $data['type'],
                    'status' => $requireApproval ? 'pending' : 'published',
                ]);
            } catch (QueryException) {
                // Unique slug collision from a concurrent request: retry with a new suffix.
                $post = null;
            }
        }
        if (! $post) {
            throw ValidationException::withMessages(['title' => __('Could not save the post. Please try again.')]);
        }
        AuditService::log('community.post.create', $post);

        if ($requireApproval) {
            return redirect()->route('community.index')->with('status', __('Your post was sent for review and will be published after approval.'));
        }

        return redirect()->route('community.show', $post->slug)->with('status', __('Saved.'));
    }

    public function reply(Request $request, string $slug)
    {
        if (! feature_enabled('community')) {
            abort(404);
        }
        $post = CommunityPost::published()->where('slug', $slug)->firstOrFail();
        $data = $request->validate(['body' => ['required', 'string', 'max:5000'], 'parent_id' => ['nullable', 'integer']]);

        $requireApproval = filter_var(site_setting('community_require_approval', config('yazd.public_defaults.community_require_approval', '1')), FILTER_VALIDATE_BOOL);
        $reply = DB::transaction(function () use ($post, $request, $data, $requireApproval) {
            $lockedPost = CommunityPost::query()->lockForUpdate()->findOrFail($post->id);
            $parentId = null;
            if (! empty($data['parent_id'])) {
                $parent = CommunityReply::query()
                    ->where('post_id', $lockedPost->id)
                    ->where('status', 'published')
                    ->lockForUpdate()
                    ->find($data['parent_id']);
                if (! $parent) {
                    throw ValidationException::withMessages(['parent_id' => __('The selected reply does not belong to this post.')]);
                }
                if ($this->replyDepth($parent) >= 3) {
                    throw ValidationException::withMessages(['parent_id' => __('Reply nesting is too deep. Reply to the main thread instead.')]);
                }
                $parentId = $parent->id;
            }
            $reply = CommunityReply::create([
                'post_id' => $lockedPost->id,
                'user_id' => $request->user()->id,
                'parent_id' => $parentId,
                'body' => $data['body'],
                'status' => $requireApproval ? 'pending' : 'published',
            ]);
            if (! $requireApproval) {
                $lockedPost->syncRepliesCount();
            }

            return $reply;
        });
        AuditService::log('community.reply.create', $reply);

        return redirect()->route('community.show', $post->slug)->with('status', __('Saved.'));
    }

    private function replyDepth(CommunityReply $reply): int
    {
        $depth = 0;
        $parentId = $reply->parent_id;
        $seen = [$reply->id];
        while ($parentId && $depth < 10 && ! in_array($parentId, $seen, true)) {
            $seen[] = $parentId;
            $parent = CommunityReply::query()->where('post_id', $reply->post_id)->find($parentId);
            if (! $parent) {
                break;
            }
            $depth++;
            $parentId = $parent->parent_id;
        }

        return $depth;
    }

    public function markAnswer(Request $request, string $slug, CommunityReply $reply)
    {
        if (! feature_enabled('community')) {
            abort(404);
        }
        $post = CommunityPost::published()->where('slug', $slug)->firstOrFail();
        abort_if($reply->post_id !== $post->id, 404);
        $user = $request->user();
        if (! ($post->user_id === $user->id || $user->hasRole('teacher', 'admin'))) {
            abort(403);
        }
        if ($reply->status !== 'published') {
            return back()->withErrors(['reply' => __('Only a visible reply can be marked as the answer.')]);
        }
        DB::transaction(function () use ($post, $reply) {
            CommunityPost::query()->lockForUpdate()->findOrFail($post->id);
            CommunityReply::query()->where('post_id', $post->id)->lockForUpdate()->get();
            $post->replies()->update(['is_answer' => false]);
            $reply->update(['is_answer' => true]);
        });
        AuditService::log('community.answer.mark', $reply, ['post_id' => $post->id]);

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
        $target = $class::query()->whereKey($data['reportable_id'])->first();
        if (! $target || ! $this->mayReport($request->user(), $target)) {
            abort(404);
        }
        $duplicate = Report::query()
            ->where('reporter_id', $request->user()->id)
            ->where('reportable_type', $class)
            ->where('reportable_id', $target->getKey())
            ->where('status', 'open')
            ->exists();
        if ($duplicate) {
            return back()->with('status', __('You already reported this item. Our team will review it.'));
        }

        try {
            $report = Report::create([
                'reporter_id' => $request->user()->id,
                'reportable_type' => $class,
                'reportable_id' => $target->getKey(),
                'open_key' => hash('sha256', $request->user()->id.'|'.$class.'|'.$target->getKey()),
                'reason' => $data['reason'],
                'details' => $data['details'] ?? null,
                'status' => 'open',
            ]);
        } catch (QueryException) {
            // Unique open_key makes duplicate prevention atomic on MySQL/MariaDB and SQLite.
            return back()->with('status', __('You already reported this item. Our team will review it.'));
        }
        AuditService::log('community.report', $report);

        return back()->with('status', __('Reported. Thank you.'));
    }

    /** A user may report published content, or a message they are part of. */
    private function mayReport($user, $target): bool
    {
        if ($target instanceof CommunityPost) {
            return $target->status === 'published';
        }
        if ($target instanceof CommunityReply) {
            return $target->status === 'published' && $target->post && $target->post->status === 'published';
        }
        if ($target instanceof ArticleComment) {
            return $target->status === 'approved';
        }
        if ($target instanceof Message) {
            return $target->conversation && $target->conversation->involves($user->id);
        }

        return false;
    }
}
