<?php

use App\Support\ProductionSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * Forward migration for installations that already recorded 001600.
 * Adds cycle curriculum snapshots, lease fencing, OTP delivery claims,
 * cycle foreign keys, certificate uniqueness and resumes historical backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        ProductionSchema::ensure();
    }

    public function down(): void
    {
        // Data-preserving forward-only migration. All additions remain safe on rollback.
    }
};
