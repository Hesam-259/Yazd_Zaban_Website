<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Copy legacy paid resource files and protected lesson attachments from the public disk
 * to the private local disk. Originals are kept as backup. Ambiguous files are only reported.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $public = Storage::disk('public');
            $local = Storage::disk('local');
        } catch (Throwable) {
            return;
        }

        $report = ['copied' => 0, 'existing' => 0, 'missing' => 0, 'failed' => 0];

        try {
            $resources = DB::table('resources')
                ->where('is_free', false)
                ->whereNotNull('file_path')
                ->get(['id', 'file_path']);

            foreach ($resources as $resource) {
                $path = ltrim((string) $resource->file_path, '/');
                if ($path === '' || str_contains($path, '..')) {
                    continue;
                }
                if ($local->exists($path)) {
                    $report['existing']++;

                    continue;
                }
                if (! $public->exists($path)) {
                    $report['missing']++;
                    Log::warning('media.privatize_missing', ['table' => 'resources', 'id' => $resource->id, 'path' => $path]);

                    continue;
                }
                try {
                    $stream = $public->readStream($path);
                    if ($stream === null) {
                        throw new RuntimeException('Cannot read public file.');
                    }
                    $local->writeStream($path, $stream);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    if ($local->exists($path) && $local->size($path) === $public->size($path)) {
                        $report['copied']++; // public copy stays as backup
                    } else {
                        $report['failed']++;
                        Log::error('media.privatize_verify_failed', ['table' => 'resources', 'id' => $resource->id, 'path' => $path]);
                    }
                } catch (Throwable $e) {
                    $report['failed']++;
                    Log::error('media.privatize_failed', ['table' => 'resources', 'id' => $resource->id, 'path' => $path, 'error' => $e->getMessage()]);
                }
            }

            $lessons = DB::table('lessons')
                ->where('downloadable', true)
                ->whereNotNull('attachment_path')
                ->get(['id', 'attachment_path']);

            foreach ($lessons as $lesson) {
                $path = ltrim((string) $lesson->attachment_path, '/');
                if ($path === '' || str_contains($path, '..')) {
                    continue;
                }
                if ($local->exists($path)) {
                    $report['existing']++;

                    continue;
                }
                if (! $public->exists($path)) {
                    $report['missing']++;
                    Log::warning('media.privatize_missing', ['table' => 'lessons', 'id' => $lesson->id, 'path' => $path]);

                    continue;
                }
                try {
                    $stream = $public->readStream($path);
                    if ($stream === null) {
                        throw new RuntimeException('Cannot read public file.');
                    }
                    $local->writeStream($path, $stream);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    if ($local->exists($path) && $local->size($path) === $public->size($path)) {
                        $report['copied']++;
                    } else {
                        $report['failed']++;
                        Log::error('media.privatize_verify_failed', ['table' => 'lessons', 'id' => $lesson->id, 'path' => $path]);
                    }
                } catch (Throwable $e) {
                    $report['failed']++;
                    Log::error('media.privatize_failed', ['table' => 'lessons', 'id' => $lesson->id, 'path' => $path, 'error' => $e->getMessage()]);
                }
            }
        } catch (Throwable $e) {
            Log::warning('media.privatize_skipped', ['error' => $e->getMessage()]);
        }

        Log::info('media.privatize_report', $report);
    }

    public function down(): void
    {
        // Private copies are intentionally kept; no user content is removed on rollback.
    }
};
