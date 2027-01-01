<?php

namespace App\Services;

use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MediaService
{
    public const ALLOWED = [
        'image' => ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'],
        'audio' => ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'webm' => 'audio/webm'],
        'document' => ['pdf' => 'application/pdf'],
        'video' => ['mp4' => 'video/mp4', 'webm' => 'video/webm'],
    ];

    /** @param string[] $groups */
    public function store(UploadedFile $file, User $user, array $groups = ['image'], string $disk = 'local', ?string $alt = null): MediaAsset
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $allowed = [];
        foreach ($groups as $group) {
            $allowed += self::ALLOWED[$group] ?? [];
        }
        // Extension is only the first check. The detected MIME type must also match the allow-list.
        if (! isset($allowed[$extension])) {
            throw new RuntimeException(__('media.invalid_type'));
        }
        $detected = $file->getMimeType();
        if (! in_array($detected, array_values($allowed), true)) {
            throw new RuntimeException(__('media.invalid_type'));
        }
        $maxKb = (int) config('yazd.uploads.max_kb', 10240);
        if ($file->getSize() > $maxKb * 1024) {
            throw new RuntimeException(__('media.too_large'));
        }

        $base = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'file';
        $filename = $base.'-'.Str::lower(Str::random(10)).'.'.$extension;
        $path = $file->storeAs('media/'.date('Y/m'), $filename, $disk);
        if (! is_string($path) || $path === '') {
            throw new RuntimeException(__('media.upload_failed'));
        }

        try {
            return DB::transaction(fn () => MediaAsset::create([
                'user_id' => $user->id,
                'disk' => $disk,
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'filename' => $filename,
                'mime_type' => $detected,
                'size' => $file->getSize(),
                'alt_text' => $alt,
                'title' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            ]));
        } catch (Throwable $e) {
            try {
                Storage::disk($disk)->delete($path);
            } catch (Throwable) {
                // Preserve the original database exception; orphan cleanup can be retried operationally.
            }

            throw $e;
        }
    }

    /** Normalize a stored local media reference for exact comparison. */
    public function normalizeReference(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $path = ltrim($value, '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, 8);
        }

        return $path === '' ? null : $path;
    }

    /** True when any content record or immutable attempt snapshot references this exact path. */
    public function isPathInUse(string $path): bool
    {
        $target = $this->normalizeReference($path);
        if ($target === null) {
            return false;
        }
        $checks = [
            ['users', 'avatar_path'], ['courses', 'thumbnail'], ['lessons', 'media_url'], ['lessons', 'attachment_path'],
            ['resources', 'file_path'], ['resources', 'media_url'], ['articles', 'cover_image'],
            ['exercises', 'media_url'], ['questions', 'image_path'], ['questions', 'audio_url'],
            ['submissions', 'audio_path'], ['homepage_sections', 'image'], ['vocabulary_words', 'audio_url'],
        ];
        foreach ($checks as [$table, $column]) {
            $found = false;
            DB::table($table)->select(['id', $column])->orderBy('id')
                ->chunkById(500, function ($rows) use ($column, $target, &$found) {
                    foreach ($rows as $row) {
                        $value = $row->{$column} ?? null;
                        if ($value !== null && $this->normalizeReference((string) $value) === $target) {
                            $found = true;

                            return false;
                        }
                    }

                    return true;
                });
            if ($found) {
                return true;
            }
        }

        // Attempt snapshots are JSON. Decode and compare exact stored paths, never LIKE.
        $snapshotFound = false;
        DB::table('exercise_attempts')->select(['id', 'question_snapshot', 'exercise_snapshot'])->orderBy('id')
            ->chunkById(200, function ($rows) use ($target, &$snapshotFound) {
                foreach ($rows as $row) {
                    foreach (['question_snapshot', 'exercise_snapshot'] as $column) {
                        $data = is_string($row->{$column}) ? json_decode($row->{$column}, true) : $row->{$column};
                        if ($this->jsonReferencesPath($data, $target)) {
                            $snapshotFound = true;

                            return false;
                        }
                    }
                }

                return true;
            });

        return $snapshotFound;
    }

    private function jsonReferencesPath(mixed $data, string $target): bool
    {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (is_string($key) && in_array($key, ['path', 'original', 'media_url', 'image_path', 'audio_url'], true) && is_string($value)) {
                    if ($this->normalizeReference($value) === $target) {
                        return true;
                    }
                    if (str_starts_with($value, 'attempt-media/') && $value === $target) {
                        return true;
                    }
                }
                if (is_array($value) && $this->jsonReferencesPath($value, $target)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A file that is still referenced by content cannot be deleted. */
    public function isInUse(MediaAsset $asset): bool
    {
        // Another media record can point to the same physical file.
        if (MediaAsset::query()->where('id', '!=', $asset->id)->where('disk', $asset->disk)->where('path', $asset->path)->exists()) {
            return true;
        }

        return $this->isPathInUse($asset->path);
    }

    public function delete(MediaAsset $asset): void
    {
        if ($this->isInUse($asset)) {
            throw new RuntimeException(__('media.in_use'));
        }
        $disk = Storage::disk($asset->disk);
        $existed = $disk->exists($asset->path);
        $deleted = $disk->delete($asset->path);
        if (! $deleted && $existed) {
            throw new RuntimeException(__('media.delete_failed'));
        }
        $asset->delete();
    }
}
