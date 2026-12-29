<?php

namespace App\Services;

use App\Models\Exercise;
use App\Models\LearningResource;
use App\Models\Lesson;
use App\Models\Question;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Authorized, private delivery of protected learning media with HTTP Range support. */
class ProtectedMediaService
{
    public function __construct(
        private EnrollmentService $enrollments,
        private ResourceControllerAccess $resources,
    ) {}

    /** Normalize a stored local media reference. Returns null for external URLs or unsafe paths. */
    public function normalizePath(?string $value): ?string
    {
        if (! $value) {
            return null;
        }
        $value = trim((string) $value);
        if (preg_match('#^(https?:)?//#i', $value) || str_starts_with($value, 'data:')) {
            return null;
        }
        if (str_contains($value, '..') || str_contains($value, "\0")) {
            return null;
        }
        $path = ltrim($value, '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, 8);
        }
        if ($path === '' || ! preg_match('#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#', $path)) {
            return null;
        }

        return $path;
    }

    public function isExternal(?string $value): bool
    {
        return (bool) ($value && preg_match('#^(https?:)?//#i', trim((string) $value)));
    }

    /** Resolve a protected reference and authorize the current request. */
    public function resolve(Request $request, string $type, int $id, string $field): array
    {
        $user = $request->user();
        switch ($type) {
            case 'lesson':
                abort_unless($field === 'media_url', 404);
                abort_unless(feature_enabled('courses'), 404);
                $lesson = Lesson::query()->with('course')->findOrFail($id);
                $course = $lesson->course;
                abort_unless($course, 404);
                $hasAccess = $this->enrollments->hasAccess($user, $course);
                $allowed = $hasAccess || ($course->isPublished() && $lesson->is_free_preview);
                abort_unless($allowed, 403);
                $model = $lesson;

                // Only an unenrolled free-preview viewer may use a legacy public copy.
                $allowPublicFallback = $lesson->is_free_preview && ! $hasAccess && $course->isPublished();

                return [$model, (string) $lesson->media_url, $this->mimeForExtension((string) $lesson->media_url), $allowPublicFallback];

            case 'exercise':
                abort_unless($field === 'media_url', 404);
                abort_unless(feature_enabled('courses'), 404);
                $exercise = Exercise::query()->findOrFail($id);
                abort_unless($this->enrollments->canAccessExercise($user, $exercise), 404);
                $model = $exercise;

                return [$model, (string) $exercise->media_url, $this->mimeForExtension((string) $exercise->media_url), false];

            case 'question':
                abort_unless(in_array($field, ['image_path', 'audio_url'], true), 404);
                abort_unless(feature_enabled('courses'), 404);
                $question = Question::query()->with('exercise.course')->findOrFail($id);
                $exercise = $question->exercise;
                abort_unless($exercise && $this->enrollments->canAccessExercise($user, $exercise), 404);
                $model = $question;

                return [$model, (string) $question->{$field}, $this->mimeForExtension((string) $question->{$field}), false];

            case 'resource':
                abort_unless($field === 'media_url', 404);
                abort_unless(feature_enabled('resources'), 404);
                $resource = LearningResource::query()->with('course')->findOrFail($id);
                $allowed = $this->resources->canDownload($user, $resource);
                if (! $allowed) {
                    abort_unless($user, 403);
                    abort(403);
                }
                $model = $resource;

                return [$model, (string) $resource->media_url, $this->mimeForExtension((string) $resource->media_url), (bool) $resource->is_free];
        }

        abort(404);
    }

    public function mimeForPath(string $path): string
    {
        return $this->mimeForExtension($path);
    }

    private function mimeForExtension(string $value): string
    {
        $extension = strtolower(pathinfo(parse_url($value, PHP_URL_PATH) ?: $value, PATHINFO_EXTENSION));
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
            'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'webm' => 'video/webm',
            'mp4' => 'video/mp4', 'pdf' => 'application/pdf',
        ];

        return $map[$extension] ?? 'application/octet-stream';
    }

    /** Build a streamed response (200 or 206) from private storage. */
    public function stream(string $path, string $mime, string $filename, bool $allowPublicFallback = false, ?Request $request = null): StreamedResponse
    {
        $safePath = $this->normalizePath($path);
        abort_unless($safePath, 404);
        $disk = 'local';
        if (! Storage::disk('local')->exists($safePath)) {
            if ($allowPublicFallback && Storage::disk('public')->exists($safePath)) {
                $disk = 'public';
            } else {
                abort(404);
            }
        }
        $storage = Storage::disk($disk);
        $size = (int) $storage->size($safePath);
        $start = 0;
        $end = $size > 0 ? $size - 1 : -1;
        $status = 200;
        $rangeHeader = $request?->header('Range');
        if ($rangeHeader) {
            if (! preg_match('/^bytes=(\d*)-(\d*)$/', trim($rangeHeader), $m)) {
                abort(416, '', ['Content-Range' => 'bytes */'.$size]);
            }
            if ($m[1] === '' && $m[2] === '') {
                abort(416, '', ['Content-Range' => 'bytes */'.$size]);
            }
            if ($m[1] === '') {
                $suffix = (int) $m[2];
                $start = max(0, $size - $suffix);
                $end = $size - 1;
            } else {
                $start = (int) $m[1];
                $end = $m[2] !== '' ? min((int) $m[2], $size - 1) : $size - 1;
            }
            if ($start > $end || $start >= $size) {
                abort(416, '', ['Content-Range' => 'bytes */'.$size]);
            }
            $status = 206;
        }

        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => (string) max(0, $end - $start + 1),
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline; filename="'.addslashes(preg_replace('/[^A-Za-z0-9_.-]/', '_', basename($filename))).'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;
        }

        return response()->stream(function () use ($storage, $safePath, $start, $end) {
            $stream = $storage->readStream($safePath);
            if (! is_resource($stream)) {
                return;
            }
            if ($start > 0) {
                fseek($stream, $start);
            }
            $remaining = $end - $start + 1;
            while ($remaining > 0 && ! feof($stream)) {
                $chunk = fread($stream, min(8192, $remaining));
                if ($chunk === false) {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
            fclose($stream);
        }, $status, $headers);
    }
}
