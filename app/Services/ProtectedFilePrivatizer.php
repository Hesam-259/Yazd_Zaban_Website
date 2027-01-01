<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProtectedFilePrivatizer
{
    /**
     * Copy protected public files to private storage in bounded chunks, verify SHA-256,
     * remove the public copy only after a verified match, and update database paths and
     * media library metadata. Dry-run reports without changing files or rows.
     *
     * @return array{copied:int,removed_public:int,existing:int,missing:int,failed:int,conflict:int,skipped:int,external:int,unresolved:int,dry_run:bool,issues:array<int,array<string,mixed>>}
     */
    public function run(bool $dryRun = false): array
    {
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $report = [
            'copied' => 0, 'removed_public' => 0, 'existing' => 0, 'missing' => 0,
            'failed' => 0, 'conflict' => 0, 'skipped' => 0, 'external' => 0,
            'unresolved' => 0, 'dry_run' => $dryRun, 'issues' => [],
        ];

        $issue = function (array $target, string $status, ?string $message = null) use (&$report, $dryRun) {
            if (count($report['issues']) < 200) {
                $report['issues'][] = $target + ['status' => $status, 'message' => $message, 'dry_run' => $dryRun];
            }
            if ($status !== 'external') {
                $report['unresolved']++;
            }
            Log::warning('media.privatize_issue', $target + ['status' => $status]);
        };

        $process = function (array $target) use (&$report, $public, $local, $dryRun, $issue) {
            $tempPath = null;
            $raw = trim((string) $target['path']);
            if ($raw === '') {
                return;
            }
            if (preg_match('#^(https?:)?//#i', $raw) || str_starts_with($raw, 'data:')) {
                $report['external']++;

                return;
            }
            $path = ltrim($raw, '/');
            if (str_starts_with($path, 'storage/')) {
                $path = substr($path, 8);
            }
            if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")
                || ! preg_match('#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#', $path)) {
                $report['skipped']++;
                $issue($target, 'malformed_path');

                return;
            }

            try {
                $localExists = $local->exists($path);
                $publicExists = $public->exists($path);
                $dbNeedsUpdate = $raw !== $path;

                if (! $publicExists) {
                    if ($localExists) {
                        $report['existing']++;
                        if (! $dryRun) {
                            if ($dbNeedsUpdate) {
                                $this->updatePath($target, $path);
                            }
                            $this->updateMediaAsset($path);
                        }
                    } else {
                        $report['missing']++;
                        $issue($target + ['normalized' => $path], 'missing');
                    }

                    return;
                }

                if ($localExists) {
                    if ($this->sameHash($public, $local, $path)) {
                        $report['existing']++;
                        if ($dryRun) {
                            return;
                        }
                        if ($dbNeedsUpdate) {
                            $this->updatePath($target, $path);
                        }
                        if ($this->hasLegitimatePublicReference($path, $target)) {
                            return;
                        }
                        if ($public->delete($path)) {
                            $report['removed_public']++;
                            $this->updateMediaAsset($path);
                        } else {
                            $report['failed']++;
                            $issue($target + ['normalized' => $path], 'delete_failed');
                        }
                    } else {
                        $report['conflict']++;
                        $issue($target + ['normalized' => $path], 'hash_conflict');
                    }

                    return;
                }

                if ($dryRun) {
                    $report['copied']++;

                    return;
                }

                $dirname = dirname($path);
                if ($dirname !== '.' && ! $local->exists($dirname)) {
                    $local->makeDirectory($dirname);
                }
                $tempPath = $path.'.privatizing-'.bin2hex(random_bytes(6));
                $stream = $public->readStream($path);
                if ($stream === null) {
                    $report['failed']++;
                    $issue($target + ['normalized' => $path], 'read_failed');

                    return;
                }
                try {
                    $written = $local->writeStream($tempPath, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                $publicHash = $public->exists($path) ? hash_file('sha256', $public->path($path)) : false;
                $privateHash = $local->exists($tempPath) ? hash_file('sha256', $local->path($tempPath)) : false;
                if (! $written || $publicHash === false || $privateHash === false || ! hash_equals($publicHash, $privateHash)) {
                    if ($local->exists($tempPath)) {
                        $local->delete($tempPath);
                    }
                    $report['failed']++;
                    $issue($target + ['normalized' => $path], 'verify_failed');

                    return;
                }
                if (! $local->move($tempPath, $path)) {
                    if ($local->exists($tempPath)) {
                        $local->delete($tempPath);
                    }
                    $report['failed']++;
                    $issue($target + ['normalized' => $path], 'private_promote_failed');

                    return;
                }
                $tempPath = null;

                $report['copied']++;
                if ($dbNeedsUpdate) {
                    $this->updatePath($target, $path);
                }
                if (! $this->hasLegitimatePublicReference($path, $target)) {
                    if ($public->delete($path)) {
                        $report['removed_public']++;
                        $this->updateMediaAsset($path);
                    } else {
                        $report['failed']++;
                        $issue($target + ['normalized' => $path], 'public_delete_failed');
                    }
                }
            } catch (Throwable $e) {
                if ($tempPath !== null && $local->exists($tempPath)) {
                    $local->delete($tempPath);
                }
                $report['failed']++;
                $issue($target, 'exception', $e->getMessage());
            }
        };

        DB::table('resources')->where('is_free', false)->orderBy('id')->select(['id', 'file_path', 'media_url'])
            ->chunkById(200, function ($rows) use ($process) {
                foreach ($rows as $r) {
                    if ($r->file_path !== null && $r->file_path !== '') {
                        $process(['table' => 'resources', 'field' => 'file_path', 'id' => (int) $r->id, 'path' => (string) $r->file_path]);
                    }
                    if ($r->media_url !== null && $r->media_url !== '') {
                        $process(['table' => 'resources', 'field' => 'media_url', 'id' => (int) $r->id, 'path' => (string) $r->media_url]);
                    }
                }
            });
        DB::table('lessons')->orderBy('id')->select(['id', 'attachment_path', 'media_url', 'downloadable', 'is_free_preview'])
            ->chunkById(200, function ($rows) use ($process) {
                foreach ($rows as $l) {
                    if ($l->downloadable && ! $l->is_free_preview && $l->attachment_path !== null && $l->attachment_path !== '') {
                        $process(['table' => 'lessons', 'field' => 'attachment_path', 'id' => (int) $l->id, 'path' => (string) $l->attachment_path]);
                    }
                    if (! $l->is_free_preview && $l->media_url !== null && $l->media_url !== '') {
                        $process(['table' => 'lessons', 'field' => 'media_url', 'id' => (int) $l->id, 'path' => (string) $l->media_url]);
                    }
                }
            });
        DB::table('exercises')->orderBy('id')->select(['id', 'media_url'])
            ->chunkById(200, function ($rows) use ($process) {
                foreach ($rows as $e) {
                    if ($e->media_url !== null && $e->media_url !== '') {
                        $process(['table' => 'exercises', 'field' => 'media_url', 'id' => (int) $e->id, 'path' => (string) $e->media_url]);
                    }
                }
            });
        DB::table('questions')->orderBy('id')->select(['id', 'image_path', 'audio_url'])
            ->chunkById(200, function ($rows) use ($process) {
                foreach ($rows as $q) {
                    if ($q->image_path !== null && $q->image_path !== '') {
                        $process(['table' => 'questions', 'field' => 'image_path', 'id' => (int) $q->id, 'path' => (string) $q->image_path]);
                    }
                    if ($q->audio_url !== null && $q->audio_url !== '') {
                        $process(['table' => 'questions', 'field' => 'audio_url', 'id' => (int) $q->id, 'path' => (string) $q->audio_url]);
                    }
                }
            });
        DB::table('submissions')->whereNotNull('audio_path')->orderBy('id')->select(['id', 'audio_path'])
            ->chunkById(200, function ($rows) use ($process) {
                foreach ($rows as $s) {
                    if ($s->audio_path !== null && $s->audio_path !== '') {
                        $process(['table' => 'submissions', 'field' => 'audio_path', 'id' => (int) $s->id, 'path' => (string) $s->audio_path]);
                    }
                }
            });

        Log::info('media.privatize_report', array_diff_key($report, ['issues' => true]));

        return $report;
    }

    /** Normalize a local media reference to its canonical storage-relative path. */
    public function normalizeReference(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || preg_match('#^(https?:)?//#i', $raw) || str_starts_with($raw, 'data:')) {
            return null;
        }
        $path = ltrim($raw, '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, 8);
        }
        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")
            || ! preg_match('#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#', $path)) {
            return null;
        }

        return $path;
    }

    /**
     * Copy one reference to private storage and verify it, without deleting the public
     * copy. Used to stage a whole course conversion before any destructive step.
     *
     * @return array{ok:bool,path:?string,message:?string}
     */
    public function stageReference(?string $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return ['ok' => true, 'path' => null, 'message' => null];
        }
        if (preg_match('#^(https?:)?//#i', $raw) || str_starts_with($raw, 'data:')) {
            return ['ok' => false, 'path' => null, 'message' => __('External URLs are public and cannot protect paid media. Upload the file to private storage.')];
        }
        $path = $this->normalizeReference($raw);
        if ($path === null) {
            return ['ok' => false, 'path' => null, 'message' => __('Invalid media path.')];
        }

        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $temp = null;
        try {
            $publicExists = $public->exists($path);
            $localExists = $local->exists($path);
            if (! $publicExists && ! $localExists) {
                return ['ok' => false, 'path' => null, 'message' => __('The media file does not exist on private or public storage.')];
            }
            if ($publicExists && $localExists) {
                if (! $this->sameHash($public, $local, $path)) {
                    return ['ok' => false, 'path' => null, 'message' => __('Public and private copies differ. Resolve the hash conflict before making this content paid.')];
                }
            } elseif ($publicExists) {
                $dirname = dirname($path);
                if ($dirname !== '.' && ! $local->exists($dirname)) {
                    $local->makeDirectory($dirname);
                }
                $stream = $public->readStream($path);
                if ($stream === null) {
                    return ['ok' => false, 'path' => null, 'message' => __('Could not read the public media file.')];
                }
                $temp = $path.'.staging-'.bin2hex(random_bytes(4));
                try {
                    $written = $local->writeStream($temp, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $publicHash = $public->exists($path) ? hash_file('sha256', $public->path($path)) : false;
                $privateHash = $local->exists($temp) ? hash_file('sha256', $local->path($temp)) : false;
                if (! $written || $publicHash === false || $privateHash === false || ! hash_equals($publicHash, $privateHash)) {
                    if ($local->exists($temp)) {
                        $local->delete($temp);
                    }

                    return ['ok' => false, 'path' => null, 'message' => __('Could not verify the private media copy.')];
                }
                // Another request may have staged the same path after the initial existence check.
                if ($local->exists($path)) {
                    $existingHash = hash_file('sha256', $local->path($path));
                    if ($existingHash === false || ! hash_equals($publicHash, $existingHash)) {
                        $local->delete($temp);
                        $temp = null;

                        return ['ok' => false, 'path' => null, 'message' => __('A conflicting private media file appeared while staging.')];
                    }
                    $local->delete($temp);
                    $temp = null;
                } elseif (! $local->move($temp, $path)) {
                    if ($local->exists($temp)) {
                        $local->delete($temp);
                    }

                    return ['ok' => false, 'path' => null, 'message' => __('Could not store the private media copy.')];
                } else {
                    $temp = null;
                }
            }

            return ['ok' => true, 'path' => $path, 'message' => null];
        } catch (Throwable $e) {
            if ($temp !== null && $local->exists($temp)) {
                $local->delete($temp);
            }
            Log::error('media.stage_reference_failed', ['path' => $path, 'error' => get_class($e)]);

            return ['ok' => false, 'path' => null, 'message' => __('Could not move the media file to private storage.')];
        }
    }

    /** Delete only the old public copy when no free/public record references the exact path. */
    public function removePublicIfUnreferenced(string $path, array $excluding = []): bool
    {
        $normalized = $this->normalizeReference($path);
        if ($normalized === null) {
            return false;
        }
        $public = Storage::disk('public');
        if (! $public->exists($normalized)) {
            if (Storage::disk('local')->exists($normalized)) {
                $this->updateMediaAsset($normalized);
            }

            return true;
        }
        if ($this->hasLegitimatePublicReference($normalized, $excluding)) {
            return true;
        }
        if (! $public->delete($normalized)) {
            Log::error('media.public_copy_removal_failed', ['path' => $normalized, 'excluding' => $excluding]);

            return false;
        }
        $this->updateMediaAsset($normalized);

        return true;
    }

    /** Restore a public copy from the verified private copy after a rolled-back conversion. */
    public function restorePublicCopy(string $path): void
    {
        $normalized = $this->normalizeReference($path);
        if ($normalized === null) {
            return;
        }
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        if ($public->exists($normalized) || ! $local->exists($normalized)) {
            return;
        }
        $temp = $normalized.'.restore-'.bin2hex(random_bytes(6));
        try {
            $dirname = dirname($normalized);
            if ($dirname !== '.' && ! $public->exists($dirname)) {
                $public->makeDirectory($dirname);
            }
            $stream = $local->readStream($normalized);
            if ($stream === null) {
                throw new \\RuntimeException('Private source could not be read.');
            }
            try {
                $written = $public->writeStream($temp, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $sourceHash = hash_file('sha256', $local->path($normalized));
            $restoredHash = $public->exists($temp) ? hash_file('sha256', $public->path($temp)) : false;
            if (! $written || $sourceHash === false || $restoredHash === false || ! hash_equals($sourceHash, $restoredHash)) {
                throw new \\RuntimeException('Restored public copy failed SHA-256 verification.');
            }
            if (! $public->move($temp, $normalized)) {
                throw new \\RuntimeException('Verified public copy could not be promoted.');
            }
            $temp = null;
        } catch (Throwable $e) {
            Log::error('media.restore_public_failed', ['path' => $normalized, 'error' => get_class($e)]);
        } finally {
            if ($temp !== null && $public->exists($temp)) {
                $public->delete($temp);
            }
        }
    }

    /** Move one local reference to private storage before content becomes paid. */
    public function privatizeReference(?string $raw, array $excluding = []): array
    {
        $staged = $this->stageReference($raw);
        if (! $staged['ok']) {
            return $staged;
        }
        $path = $staged['path'];
        if ($path === null) {
            return $staged;
        }
        try {
            $this->updateMediaAsset($path);
            if (! $this->removePublicIfUnreferenced($path, $excluding)) {
                return ['ok' => false, 'path' => null, 'message' => __('Could not remove the old public media copy.')];
            }

            return ['ok' => true, 'path' => $path, 'message' => null];
        } catch (Throwable $e) {
            Log::error('media.privatize_reference_failed', ['path' => $path, 'error' => get_class($e)]);

            return ['ok' => false, 'path' => null, 'message' => __('Could not move the media file to private storage.')];
        }
    }

    /**
     * True when a free/public content item references the exact normalized physical path.
     * Never use substring or SQL LIKE matching here: basenames are not file identity.
     */
    private function hasLegitimatePublicReference(string $path, array $excluding = []): bool
    {
        $target = $this->normalizeReference($path);
        if ($target === null) {
            return false;
        }
        $skip = fn (string $table, int $id, string $field) => ($excluding['table'] ?? null) === $table
            && (int) ($excluding['id'] ?? 0) === $id
            && (! isset($excluding['field']) || $excluding['field'] === $field);

        $sources = [
            ['lessons', ['media_url', 'attachment_path'], fn ($q) => $q->where('is_free_preview', true)],
            ['resources', ['file_path', 'media_url'], fn ($q) => $q->where('is_free', true)],
            ['users', ['avatar_path'], null],
            ['courses', ['thumbnail'], null],
            ['articles', ['cover_image'], null],
            ['homepage_sections', ['image'], null],
            ['vocabulary_words', ['audio_url'], null],
            ['exercises', ['media_url'], fn ($q) => $q->where(function ($free) {
                $free->whereNull('course_id')->orWhereExists(function ($course) {
                    $course->select(DB::raw(1))->from('courses')
                        ->whereColumn('courses.id', 'exercises.course_id')
                        ->whereRaw('COALESCE(CASE WHEN sale_price IS NOT NULL AND sale_price < price THEN sale_price ELSE price END, 0) = 0');
                });
            })],
            ['questions', ['image_path', 'audio_url'], fn ($q) => $q->whereExists(function ($exercise) {
                $exercise->select(DB::raw(1))->from('exercises as e')
                    ->leftJoin('courses as c', 'c.id', '=', 'e.course_id')
                    ->whereColumn('e.id', 'questions.exercise_id')
                    ->where(function ($free) {
                        $free->whereNull('e.course_id')
                            ->orWhereRaw('COALESCE(CASE WHEN c.sale_price IS NOT NULL AND c.sale_price < c.price THEN c.sale_price ELSE c.price END, 0) = 0');
                    });
            })],
        ];

        foreach ($sources as [$table, $columns, $scope]) {
            $found = false;
            $query = DB::table($table)->select(array_merge(['id'], $columns))->orderBy('id');
            if ($scope) {
                $scope($query);
            }
            $query->chunkById(500, function ($rows) use ($columns, $target, $skip, $table, &$found) {
                foreach ($rows as $row) {
                    foreach ($columns as $column) {
                        if ($skip($table, (int) $row->id, $column)) {
                            continue;
                        }
                        $value = $row->{$column} ?? null;
                        if ($value !== null && $this->normalizeReference((string) $value) === $target) {
                            $found = true;

                            return false;
                        }
                    }
                }

                return true;
            });
            if (! empty($found)) {
                return true;
            }
        }

        return false;
    }

    private function updatePath(array $target, string $path): void
    {
        $allowed = ['resources', 'lessons', 'exercises', 'questions', 'submissions'];
        $fields = ['file_path', 'media_url', 'attachment_path', 'image_path', 'audio_url'];
        if (! in_array($target['table'], $allowed, true) || ! in_array($target['field'], $fields, true)) {
            return;
        }
        DB::table($target['table'])->where('id', $target['id'])->update([$target['field'] => $path]);
    }

    public function updateMediaAsset(string $path): void
    {
        DB::table('media_assets')->where('disk', 'public')->where('path', $path)->update(['disk' => 'local', 'updated_at' => now()]);
    }

    private function sameHash($public, $local, string $path): bool
    {
        $publicHash = hash_file('sha256', $public->path($path));
        $localHash = hash_file('sha256', $local->path($path));

        return $publicHash !== false && $localHash !== false && hash_equals($publicHash, $localHash);
    }
}
