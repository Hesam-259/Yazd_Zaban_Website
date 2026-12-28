<?php

use App\Support\ReleaseSchemaGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds question order storage and required foreign keys on MySQL/MariaDB.
 * It fails clearly when an orphan row prevents a required constraint; it never deletes data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exercise_attempts', 'question_order')) {
            Schema::table('exercise_attempts', function (Blueprint $table) {
                $table->json('question_order')->nullable();
            });
        }

        ReleaseSchemaGuard::ensureForeignKeys();
    }

    public function down(): void
    {
        ReleaseSchemaGuard::dropForeignKeys();

        if (Schema::hasColumn('exercise_attempts', 'question_order')) {
            Schema::table('exercise_attempts', function (Blueprint $table) {
                $table->dropColumn('question_order');
            });
        }
    }
};
