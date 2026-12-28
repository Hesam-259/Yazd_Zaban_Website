<?php

namespace App\Http\Controllers;

use App\Models\LearningResource;
use App\Services\EnrollmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ResourceController extends Controller
{
    public function __construct(private EnrollmentService $enrollments) {}

    /**
     * Resource access policy (server-side):
     * - Resource feature flag must be enabled.
     * - Free resource: anyone.
     * - Paid resource with a course: admin, the course teacher, or a user with active enrollment.
     * - Paid resource without a course: administrators only.
     */
    public function canDownload($user, LearningResource $resource): bool
    {
        if (! feature_enabled('resources')) {
            return false;
        }
        if ($resource->is_free) {
            return true;
        }
        if (! $user || ! $user->is_active) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if (! $resource->course_id) {
            return false;
        }
        $course = $resource->course;

        return $course ? $this->enrollments->hasAccess($user, $course) : false;
    }

    public function index(Request $request)
    {
        if (! feature_enabled('resources')) {
            abort(404);
        }
        $query = LearningResource::published()->with('category');
        if ($q = trim((string) $request->input('q'))) {
            // Never search protected bodies; paid content must not leak through search results.
            $query->where(fn ($b) => $b->where('title', 'like', "%{$q}%")->orWhere('summary', 'like', "%{$q}%"));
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

    public function show(Request $request, string $slug)
    {
        if (! feature_enabled('resources')) {
            abort(404);
        }
        $resource = LearningResource::published()->where('slug', $slug)->firstOrFail();

        return view('resources.show', [
            'resource' => $resource,
            'canDownload' => $this->canDownload($request->user(), $resource),
            'related' => LearningResource::published()->where('type', $resource->type)->where('id', '!=', $resource->id)->latest()->limit(4)->get(),
        ]);
    }

    public function download(Request $request, string $slug)
    {
        if (! feature_enabled('resources')) {
            abort(404);
        }
        $resource = LearningResource::published()->where('slug', $slug)->firstOrFail();

        if (! $this->canDownload($request->user(), $resource)) {
            if (! $request->user()) {
                return redirect()->route('login')->with('status', __('auth.login_required'));
            }
            abort(403);
        }
        if (! $resource->file_path) {
            abort(404);
        }
        abort_if(str_contains($resource->file_path, '..') || str_starts_with($resource->file_path, '/'), 404);

        $resource->increment('downloads');

        // Private storage first; legacy public files remain readable for already uploaded content.
        if (Storage::disk('local')->exists($resource->file_path)) {
            return Storage::disk('local')->download($resource->file_path, basename($resource->file_path), [
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        // Legacy public fallback is allowed only for free resources. Paid files must be private.
        if ($resource->is_free && Storage::disk('public')->exists($resource->file_path)) {
            return Storage::disk('public')->download($resource->file_path, basename($resource->file_path), [
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        abort(404);
    }
}
