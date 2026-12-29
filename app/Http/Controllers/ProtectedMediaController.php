<?php

namespace App\Http\Controllers;

use App\Models\ExerciseAttempt;
use App\Services\ProtectedMediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProtectedMediaController extends Controller
{
    public function __construct(private ProtectedMediaService $media) {}

    public function show(Request $request, string $type, int $id, string $field)
    {
        [$model, $value, $mime, $allowPublicFallback] = $this->media->resolve($request, $type, $id, $field);
        abort_if($this->media->isExternal($value), 404);
        $path = $this->media->normalizePath($value);
        abort_unless($path, 404);

        return $this->media->stream($path, $mime, basename($path), $allowPublicFallback, $request);
    }

    /** Serve immutable media referenced by an attempt snapshot (including question media). */
    public function attempt(Request $request, ExerciseAttempt $attempt, int $questionId, string $field)
    {
        $user = $request->user();
        abort_unless($user, 403);
        $exercise = $attempt->exercise;
        $isGrader = $user->isAdmin()
            || ($user->isTeacher() && $exercise && ($exercise->course?->teacher_id === $user->id || $exercise->created_by === $user->id));
        abort_unless((int) $attempt->user_id === (int) $user->id || $isGrader, 403);
        abort_unless(in_array($field, ['image_path', 'audio_url', 'media_url'], true), 404);

        $path = null;
        $original = null;
        if ($field === 'media_url') {
            abort_unless($questionId === 0, 404);
            $snapshot = $attempt->exercise_snapshot ?? [];
            $media = $snapshot['media_snapshot'] ?? null;
            $original = $snapshot['media_url'] ?? null;
            if (is_array($media)) {
                $path = $media['path'] ?? null;
            }
        } else {
            $snapshot = $attempt->question_snapshot ?? [];
            $entry = collect($snapshot)->firstWhere('id', $questionId);
            abort_unless(is_array($entry), 404);
            $media = $field === 'image_path' ? ($entry['image_media'] ?? null) : ($entry['audio_media'] ?? null);
            $original = $entry[$field] ?? null;
            if (is_array($media)) {
                $path = $media['path'] ?? null;
            }
            // Legacy attempt without a media snapshot falls back to the stored path explicitly.
            if (! $path && $original) {
                $path = $original;
            }
        }
        abort_if($path && $this->media->isExternal($path), 404);
        $safe = $this->media->normalizePath($path);
        abort_unless($safe, 404);
        abort_unless(Storage::disk('local')->exists($safe), 404);

        return $this->media->stream($safe, $this->media->mimeForPath($safe), basename($safe), false, $request);
    }
}
