<?php

use App\Services\ProtectedFilePrivatizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Move protected paid files from the public disk to private storage.
 * The public original is removed only after a SHA-256 match confirms the private copy.
 * Rollback never exposes protected files again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = app(ProtectedFilePrivatizer::class)->run();
        if ($report['unresolved'] > 0) {
            $sample = collect($report['issues'])->take(5)->map(fn ($i) => "{$i['table']}.{$i['field']}#{$i['id']}:{$i['status']}")->implode(', ');
            throw new RuntimeException("Protected file migration has {$report['unresolved']} unresolved reference(s): {$sample}. Fix them with php artisan media:privatize --dry-run, then run php artisan migrate.");
        }
    }

    public function down(): void
    {
        // Private files stay private. No file is copied back to public storage.
    }
};
