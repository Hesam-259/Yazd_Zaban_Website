<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArticleComment;
use App\Models\CommunityPost;
use App\Models\CommunityReply;
use App\Models\Report;
use App\Models\Review;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ModerationController extends Controller
{
    public function reviews()
    {
        return view('admin.moderation.reviews', [
            'reviews' => Review::with(['user', 'course'])->latest()->paginate(20),
        ]);
    }

    public function updateReview(Request $request, Review $review)
    {
        $data = $request->validate(['status' => ['required', 'in:pending,approved,rejected']]);
        $review->update($data);
        AuditService::log('moderation.review', $review, $data);

        return back()->with('status', __('Saved.'));
    }

    public function comments()
    {
        return view('admin.moderation.comments', [
            'comments' => ArticleComment::with(['user', 'article'])->latest()->paginate(20),
        ]);
    }

    public function updateComment(Request $request, ArticleComment $comment)
    {
        $data = $request->validate(['status' => ['required', 'in:pending,approved,rejected']]);
        $comment->update($data);
        AuditService::log('moderation.comment', $comment, $data);

        return back()->with('status', __('Saved.'));
    }

    public function reports()
    {
        return view('admin.moderation.reports', [
            'reports' => Report::with('reporter')->latest()->paginate(20),
        ]);
    }

    public function resolveReport(Request $request, Report $report)
    {
        $data = $request->validate(['status' => ['required', 'in:open,resolved,dismissed']]);
        $openKey = $data['status'] === 'open'
            ? hash('sha256', $report->reporter_id.'|'.$report->reportable_type.'|'.$report->reportable_id)
            : null;
        $report->update(['status' => $data['status'], 'open_key' => $openKey, 'resolved_by' => $request->user()->id]);
        AuditService::log('moderation.report', $report, $data);

        return back()->with('status', __('Saved.'));
    }

    public function community()
    {
        return view('admin.moderation.community', [
            'posts' => CommunityPost::with('user')->latest()->paginate(20),
            'replies' => CommunityReply::with(['user', 'post'])->latest()->paginate(20, ['*'], 'replies_page'),
        ]);
    }

    public function updatePost(Request $request, CommunityPost $post)
    {
        $data = $request->validate(['status' => ['required', 'in:published,hidden']]);
        $post->update($data);
        AuditService::log('moderation.post', $post, $data);

        return back()->with('status', __('Saved.'));
    }

    public function updateReply(Request $request, CommunityReply $reply)
    {
        $data = $request->validate(['status' => ['required', 'in:published,hidden']]);
        DB::transaction(function () use ($reply, $data) {
            $post = CommunityPost::query()->lockForUpdate()->findOrFail($reply->post_id);
            $locked = CommunityReply::query()->lockForUpdate()->findOrFail($reply->id);
            $locked->update($data);
            $post->syncRepliesCount();
        });
        AuditService::log('moderation.reply', $reply, $data);

        return back()->with('status', __('Saved.'));
    }
}
