<?php

namespace App\Http\Controllers;

use App\Models\LearningResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ResourceController extends Controller
{
    public function index(Request $request)
    {
        if (! feature_enabled('resources')) {
            abort(404);
        }
        $query = LearningResource::published()->with('category');
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($b) => $b->where('title', 'like', "%{$q}%")->orWhere('summary', 'like', "%{$q}%")->orWhere('body', 'like', "%{$q}%"));
        }
        if (isset(LearningResource::TYPES[$request->input('type')])) {
            $query->where('type', $request->input('type'));
        }
        if (in_array($request->input('level'), config('yazd.levels'), true)) {
            $query->where('level', $request->input('level'));
        }

        return view('resources.index', [
            'resources' => $query->latest()->paginate(9)->withQueryString(),
            'types' => LearningResource::TYPES,
        ]);
    }

    public function show(string $slug)
    {
        if (! feature_enabled('resources')) {
            abort(404);
        }
        $resource = LearningResource::published()->where('slug', $slug)->firstOrFail();

        return view('resources.show', [
            'resource' => $resource,
            'related' => LearningResource::published()->where('type', $resource->type)->where('id', '!=', $resource->id)->latest()->limit(4)->get(),
        ]);
    }

    public function download(string $slug)
    {
        $resource = LearningResource::published()->where('slug', $slug)->firstOrFail();
        if (! $resource->is_free && ! auth()->check()) {
            return redirect()->route('login')->with('status', __('auth.login_required'));
        }
        if (! $resource->file_path) {
            abort(404);
        }
        $resource->increment('downloads');
        if (is_file(public_path($resource->file_path))) {
            return response()->download(public_path($resource->file_path));
        }
        if (Storage::disk('public')->exists($resource->file_path)) {
            return Storage::disk('public')->download($resource->file_path);
        }
        abort(404);
    }
}
