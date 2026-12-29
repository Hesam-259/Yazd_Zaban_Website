<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\UserVocabulary;
use App\Models\VocabularyDeck;
use App\Models\VocabularyWord;
use App\Services\VocabularyService;
use Illuminate\Http\Request;

class VocabularyController extends Controller
{
    public function __construct(private VocabularyService $vocabulary) {}

    public function index(Request $request)
    {
        if (! feature_enabled('vocabulary')) {
            abort(404);
        }
        $userId = $request->user()->id;
        $decks = VocabularyDeck::query()->where('is_public', true)->withCount('words')->orderBy('level')->get();
        $entries = UserVocabulary::query()->where('user_id', $userId);

        return view('student.vocabulary.index', [
            'decks' => $decks,
            'totalWords' => (clone $entries)->count(),
            'dueCount' => (clone $entries)->where('due_at', '<=', now())->count(),
            'knownCount' => (clone $entries)->where('status', 'known')->count(),
            'difficultCount' => (clone $entries)->where('status', 'difficult')->count(),
        ]);
    }

    public function deck(Request $request, VocabularyDeck $deck)
    {
        if (! feature_enabled('vocabulary')) {
            abort(404);
        }
        abort_unless($deck->is_public || $request->user()->isAdmin(), 404);
        $entries = UserVocabulary::query()->where('user_id', $request->user()->id)->whereIn('word_id', $deck->words()->pluck('id'))->get()->keyBy('word_id');

        return view('student.vocabulary.deck', ['deck' => $deck->load('words'), 'entries' => $entries]);
    }

    public function addWord(Request $request, VocabularyWord $word)
    {
        if (! feature_enabled('vocabulary')) {
            abort(404);
        }
        $this->vocabulary->addWord($request->user(), $word);

        return back()->with('status', __('Saved.'));
    }

    public function study(Request $request)
    {
        if (! feature_enabled('vocabulary')) {
            abort(404);
        }
        $query = UserVocabulary::query()->where('user_id', $request->user()->id)->where('due_at', '<=', now())->with('word.deck')->orderBy('due_at');
        if ($request->filled('deck')) {
            $deck = VocabularyDeck::query()->findOrFail($request->integer('deck'));
            abort_unless($deck->is_public || $request->user()->isAdmin(), 404);
            $query->whereHas('word', fn ($w) => $w->where('deck_id', $deck->id));
        }
        $due = $query->limit(20)->get();

        return view('student.vocabulary.study', ['entries' => $due]);
    }

    public function review(Request $request)
    {
        if (! feature_enabled('vocabulary')) {
            abort(404);
        }
        $data = $request->validate([
            'entry_id' => ['required', 'integer'],
            'result' => ['required', 'in:correct,wrong'],
        ]);
        $entry = UserVocabulary::query()->where('user_id', $request->user()->id)->findOrFail($data['entry_id']);
        $this->vocabulary->review($entry, $data['result'] === 'correct', $request->user());

        return back()->with('status', __('Saved.'));
    }

    public function myWords(Request $request)
    {
        if (! feature_enabled('vocabulary')) {
            abort(404);
        }
        $query = UserVocabulary::query()->where('user_id', $request->user()->id)->with('word.deck');
        if (in_array($request->input('status'), ['learning', 'known', 'difficult'], true)) {
            $query->where('status', $request->input('status'));
        }

        return view('student.vocabulary.mine', ['entries' => $query->latest()->paginate(30)->withQueryString()]);
    }
}
