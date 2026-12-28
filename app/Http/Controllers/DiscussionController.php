<?php

namespace App\Http\Controllers;

use App\Models\DiscussionSession;
use App\Models\Faq;
use App\Services\Payment\PaymentManager;
use Illuminate\Http\Request;

class DiscussionController extends Controller
{
    public function index(Request $request)
    {
        if (! feature_enabled('discussion')) {
            abort(404);
        }
        $query = DiscussionSession::upcoming()->with('teacher')
            ->withCount(['registrations as confirmed_count' => fn ($q) => $q->whereIn('status', DiscussionSession::OCCUPYING_STATUSES)]);
        if (in_array($request->input('level'), config('yazd.levels'), true)) {
            $query->where('level', $request->input('level'));
        }
        if ($category = $request->input('topic')) {
            $query->where('topic_category', $category);
        }
        if (in_array($request->input('format'), ['online', 'in_person'], true)) {
            $query->where('format', $request->input('format'));
        }

        return view('discussion.index', [
            'sessions' => $query->orderBy('starts_at')->paginate(9)->withQueryString(),
            'topicCategories' => DiscussionSession::query()->whereNotNull('topic_category')->distinct()->orderBy('topic_category')->pluck('topic_category'),
            'faqs' => Faq::query()->where('is_published', true)->where('category', 'discussion')->orderBy('position')->get(),
        ]);
    }

    public function show(Request $request, string $slug)
    {
        if (! feature_enabled('discussion')) {
            abort(404);
        }
        $session = DiscussionSession::query()->where('slug', $slug)->where('is_published', true)
            ->with('teacher')
            ->withCount(['registrations as confirmed_count' => fn ($q) => $q->whereIn('status', DiscussionSession::OCCUPYING_STATUSES)])
            ->firstOrFail();
        $registration = $request->user()
            ? $session->registrations()->where('user_id', $request->user()->id)->first()
            : null;

        return view('discussion.show', [
            'session' => $session,
            'registration' => $registration,
            'paymentConfigured' => app(PaymentManager::class)->isConfigured(),
            'related' => DiscussionSession::upcoming()->where('id', '!=', $session->id)->where('level', $session->level)->orderBy('starts_at')->limit(3)->get(),
        ]);
    }
}
