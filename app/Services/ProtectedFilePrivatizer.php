<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Copies protected public files to private storage, verifies both copies with SHA-256,
 * and removes the public original only after a matching private copy exists.
 * It is safe to run more than once. Unmapped files are never deleted.
 */
class ProtectedFilePrivatizer
{
    /** @return array{copied:int,removed_public:int,existing:int,missing:int,failed:int,conflict:int,skipped:int} */
    public function run(): array
    {
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $report = [
            'copied' => 0, 'removed_public' => 0, 'existing' => 0,
            'missing' => 0, 'failed' => 0, 'conflict' => 0, 'skipped' => 0,
        ];

        $targets = [];
        DB::table('resources')
            ->where('is_free', false)
            ->whereNotNull('file_path')
            ->orderBy('id')
            ->get(['id', 'file_path'])
            ->each(function ($resource) use (&$targets) {
                $targets[] = ['table' => 'resources', 'id' => $resource->id, 'path' => $resource->file_path];
            });

        DB::table('lessons')
            ->where('downloadable', true)
            ->where('is_free_preview', false)
            ->whereNotNull('attachment_path')
            ->orderBy('id')
            ->get(['id', 'attachment_path'])
            ->each(function ($lesson) use (&$targets) {
                $targets[] = ['table' => 'lessons', 'id' => $lesson->id, 'path' => $lesson->attachment_path];
            });

        foreach ($targets as $target) {
            $path = ltrim((string) $target['path'], '/');
            if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")) {
                $report['skipped']++;
                Log::warning('media.privatize_skipped_path', $target);

                continue;
            }

            try {
                $localExists = $local->exists($path);
                $publicExists = $public->exists($path);

                if (! $publicExists) {
                    if ($localExists) {
                        $report['existing']++;
                    } else {
                        $report['missing']++;
                        Log::warning('media.privatize_missing', $target);
                    }

                    continue;
                }

                if ($localExists) {
                    if ($this->sameHash($public, $local, $path)) {
                        $report['existing']++;
                        if ($public->delete($path)) {
                            $report['removed_public']++;
                        } else {
                            $report['failed']++;
                            Log::error('media.privatize_delete_failed', $target);
                        }
                    } else {
                        // Never delete a public file when the private copy differs.
                        $report['conflict']++;
                        Log::error('media.privatize_hash_conflict', $target);
                    }

                    continue;
                }

                $stream = $public->readStream($path);
                if ($stream === null) {
                    throw new RuntimeException('Cannot read public file.');
                }
                $local->writeStream($path, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }

                if (! $local->exists($path) || ! $this->sameHash($public, $local, $path)) {
                    $report['failed']++;
                    Log::error('media.privatize_verify_failed', $target);

                    continue;
                }

                $report['copied']++;
                if ($public->delete($path)) {
                    $report['removed_public']++;
                } else {
                    $report['failed']++;
                    Log::error('media.privatize_delete_failed', $target);
                }
            } catch (Throwable $e) {
                $report['failed']++;
                Log::error('media.privatize_failed', $target + ['error' => $e->getMessage()]);
            }
        }

        Log::info('media.privatize_report', $report);

        return $report;
    }

    private function sameHash($public, $local, string $path): bool
    {
        $publicHash = hash_file('sha256', $public->path($path));
        $localHash = hash_file('sha256', $local->path($path));

        return $publicHash !== false && $localHash !== false && hash_equals($publicHash, $localHash);
    }
}
