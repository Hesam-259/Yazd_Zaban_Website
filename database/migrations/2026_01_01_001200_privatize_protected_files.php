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
        app(ProtectedFilePrivatizer::class)->run();
    }

    public function down(): void
    {
        // Private files stay private. No file is copied back to public storage.
    }
};
