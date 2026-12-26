<?php

namespace App\Http\Controllers;

use App\Models\PlacementQuestion;
use App\Services\PlacementService;
use Illuminate\Http\Request;

class PlacementController extends Controller
{
    public function __construct(private PlacementService $placement) {}

    public function index()
    {
        if (! feature_enabled('placement')) {
            abort(404);
        }
        $questions = PlacementQuestion::query()->where('is_active', true)->orderBy('position')->orderBy('id')->get();

        return view('placement.index', compact('questions'));
    }

    public function submit(Request $request)
    {
        if (! feature_enabled('placement')) {
            abort(404);
        }
        $request->validate(['answers' => ['nullable', 'array']]);
        $answers = $request->input('answers', []);
        $questions = PlacementQuestion::query()->where('is_active', true)->orderBy('position')->orderBy('id')->get();
        if ($questions->isEmpty()) {
            return redirect()->route('placement.index')->withErrors(['placement' => __('No questions are active yet.')]);
        }
        $result = $this->placement->grade($answers, $request->user(), $request->ip());
        $request->session()->flash('placement_result', $result);

        return redirect()->route('placement.result');
    }

    public function result(Request $request)
    {
        $result = $request->session()->get('placement_result');
        if (! $result) {
            return redirect()->route('placement.index');
        }

        return view('placement.result', ['result' => $result]);
    }
}
