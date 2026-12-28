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
        app(ProtectedFilePrivatizer::class)->run();
    }

    public function down(): void
    {
        // Never restore protected files to the public disk.
    }
};
