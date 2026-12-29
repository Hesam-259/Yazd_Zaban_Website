<?php

namespace App\Services;

use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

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

        return MediaAsset::create([
            'user_id' => $user->id,
            'disk' => $disk,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'filename' => $filename,
            'mime_type' => $detected,
            'size' => $file->getSize(),
            'alt_text' => $alt,
            'title' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
        ]);
    }

    /** A file that is still referenced by content cannot be deleted. */
    public function isInUse(MediaAsset $asset): bool
    {
        // Another media record can point to the same physical file.
        if (MediaAsset::query()->where('id', '!=', $asset->id)->where('disk', $asset->disk)->where('path', $asset->path)->exists()) {
            return true;
        }
        $needles = ['%'.$asset->path.'%', '%'.basename($asset->path).'%'];

        $checks = [
            ['users', 'avatar_path'], ['courses', 'thumbnail'], ['lessons', 'media_url'], ['lessons', 'attachment_path'],
            ['resources', 'file_path'], ['resources', 'media_url'], ['articles', 'cover_image'],
            ['exercises', 'media_url'], ['questions', 'image_path'], ['questions', 'audio_url'],
            ['submissions', 'audio_path'], ['homepage_sections', 'image'], ['vocabulary_words', 'audio_url'],
        ];
        foreach ($checks as [$table, $column]) {
            foreach ($needles as $needle) {
                if (DB::table($table)->where($column, 'like', $needle)->exists()) {
                    return true;
                }
            }
        }

        // Immutable exercise attempt snapshots can still reference a file after the live question changes.
        foreach ($needles as $needle) {
            if (DB::table('exercise_attempts')->where('question_snapshot', 'like', $needle)->exists()
                || DB::table('exercise_attempts')->where('exercise_snapshot', 'like', $needle)->exists()) {
                return true;
            }
        }

        return false;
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
