<?php

use App\Support\ReleaseSchemaGuard;
use Illuminate\Database\Migrations\Migration;

/** Ensure installations that ran an older 001100 migration still get every required foreign key. */
return new class extends Migration
{
    public function up(): void
    {
        ReleaseSchemaGuard::ensureForeignKeys();
    }

    public function down(): void
    {
        // Constraints are owned and rolled back by 001100. Keep this migration non-destructive.
    }
};
