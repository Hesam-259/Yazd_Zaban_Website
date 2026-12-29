<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProtectedFilePrivatizer
{
    /**
     * Copy protected public files to private storage, verify SHA-256, remove the public
     * copy only after a verified match, and update database paths that used /storage/.
     * Dry-run reports without changing files or rows. Unresolved references block success.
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

        $targets = [];
        $push = function (string $table, string $field, $id, $path) use (&$targets) {
            if ($path !== null && $path !== '') {
                $targets[] = ['table' => $table, 'field' => $field, 'id' => (int) $id, 'path' => (string) $path];
            }
        };

        DB::table('resources')->where('is_free', false)->orderBy('id')->get(['id', 'file_path', 'media_url'])
            ->each(function ($r) use ($push) {
                $push('resources', 'file_path', $r->id, $r->file_path);
                $push('resources', 'media_url', $r->id, $r->media_url);
            });
        DB::table('lessons')->orderBy('id')->get(['id', 'attachment_path', 'media_url', 'downloadable', 'is_free_preview'])
            ->each(function ($l) use ($push) {
                if ($l->downloadable && ! $l->is_free_preview) {
                    $push('lessons', 'attachment_path', $l->id, $l->attachment_path);
                }
                if (! $l->is_free_preview) {
                    $push('lessons', 'media_url', $l->id, $l->media_url);
                }
            });
        DB::table('exercises')->orderBy('id')->get(['id', 'media_url'])
            ->each(fn ($e) => $push('exercises', 'media_url', $e->id, $e->media_url));
        DB::table('questions')->orderBy('id')->get(['id', 'image_path', 'audio_url'])
            ->each(function ($q) use ($push) {
                $push('questions', 'image_path', $q->id, $q->image_path);
                $push('questions', 'audio_url', $q->id, $q->audio_url);
            });
        DB::table('submissions')->whereNotNull('audio_path')->orderBy('id')->get(['id', 'audio_path'])
            ->each(fn ($s) => $push('submissions', 'audio_path', $s->id, $s->audio_path));

        $issue = function (array $target, string $status, ?string $message = null) use (&$report, $dryRun) {
            $report['issues'][] = $target + ['status' => $status, 'message' => $message, 'dry_run' => $dryRun];
            if ($status !== 'external') {
                $report['unresolved']++;
            }
            Log::warning('media.privatize_issue', $target + ['status' => $status]);
        };

        foreach ($targets as $target) {
            $raw = trim($target['path']);
            if (preg_match('#^(https?:)?//#i', $raw) || str_starts_with($raw, 'data:')) {
                $report['external']++;

                continue;
            }
            $path = ltrim($raw, '/');
            if (str_starts_with($path, 'storage/')) {
                $path = substr($path, 8);
            }
            if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")
                || ! preg_match('#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#', $path)) {
                $report['skipped']++;
                $issue($target, 'malformed_path');

                continue;
            }

            try {
                $localExists = $local->exists($path);
                $publicExists = $public->exists($path);
                $dbNeedsUpdate = $raw !== $path;

                if (! $publicExists) {
                    if ($localExists) {
                        $report['existing']++;
                        if ($dbNeedsUpdate && ! $dryRun) {
                            $this->updatePath($target, $path);
                        }
                    } else {
                        $report['missing']++;
                        $issue($target + ['normalized' => $path], 'missing');
                    }

                    continue;
                }

                if ($localExists) {
                    if ($this->sameHash($public, $local, $path)) {
                        $report['existing']++;
                        if ($dryRun) {
                            continue;
                        }
                        if ($public->delete($path)) {
                            $report['removed_public']++;
                            if ($dbNeedsUpdate) {
                                $this->updatePath($target, $path);
                            }
                        } else {
                            $report['failed']++;
                            $issue($target + ['normalized' => $path], 'delete_failed');
                        }
                    } else {
                        $report['conflict']++;
                        $issue($target + ['normalized' => $path], 'hash_conflict');
                    }

                    continue;
                }

                if ($dryRun) {
                    $report['copied']++;

                    continue;
                }

                $dirname = dirname($path);
                if ($dirname !== '.' && ! $local->exists($dirname)) {
                    $local->makeDirectory($dirname);
                }
                $stream = $public->readStream($path);
                if ($stream === null) {
                    $report['failed']++;
                    $issue($target + ['normalized' => $path], 'read_failed');

                    continue;
                }
                $local->writeStream($path, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }

                if (! $local->exists($path) || ! $this->sameHash($public, $local, $path)) {
                    $report['failed']++;
                    $issue($target + ['normalized' => $path], 'verify_failed');

                    continue;
                }

                $report['copied']++;
                if ($dbNeedsUpdate) {
                    $this->updatePath($target, $path);
                }
                if ($public->delete($path)) {
                    $report['removed_public']++;
                } else {
                    $report['failed']++;
                    $issue($target + ['normalized' => $path], 'public_delete_failed');
                }
            } catch (Throwable $e) {
                $report['failed']++;
                $issue($target, 'exception', $e->getMessage());
            }
        }

        $report['issues'] = array_slice($report['issues'], 0, 200);
        Log::info('media.privatize_report', array_diff_key($report, ['issues' => true]));

        return $report;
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

    private function sameHash($public, $local, string $path): bool
    {
        $publicHash = hash_file('sha256', $public->path($path));
        $localHash = hash_file('sha256', $local->path($path));

        return $publicHash !== false && $localHash !== false && hash_equals($publicHash, $localHash);
    }
}
