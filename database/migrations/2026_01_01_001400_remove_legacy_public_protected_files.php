<?php

use App\Services\ProtectedFilePrivatizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Existing installations already ran the first privatization migration.
 * This repeatable pass removes legacy public copies after SHA-256 verification.
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = app(ProtectedFilePrivatizer::class)->run();
        if ($report['unresolved'] > 0) {
            $sample = collect($report['issues'])->take(5)->map(fn ($i) => "{$i['table']}.{$i['field']}#{$i['id']}:{$i['status']}")->implode(', ');
            throw new RuntimeException("Legacy protected file cleanup has {$report['unresolved']} unresolved reference(s): {$sample}. Run php artisan media:privatize --dry-run, resolve them, then migrate again.");
        }
    }

    public function down(): void
    {
        // Never restore protected files to the public disk.
    }
};
