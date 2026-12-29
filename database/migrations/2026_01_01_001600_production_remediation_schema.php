<?php

use App\Support\ProductionSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ProductionSchema::ensure();
    }

    public function down(): void
    {
        // Additive history columns, cycle rows and backfilled links are kept on rollback
        // to avoid data loss. Keeping the full schema also makes a later migrate idempotent.
    }
};
