<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('submissions', 'cycle_id')) {
            Schema::table('submissions', function (Blueprint $table) {
                $table->foreignId('cycle_id')->nullable()->after('course_id')->constrained('enrollment_cycles')->nullOnDelete();
            });
        }
        if (! Schema::hasColumn('submissions', 'prompt_media_url')) {
            Schema::table('submissions', function (Blueprint $table) {
                $table->string('prompt_media_url')->nullable()->after('prompt');
            });
        }
        if (! Schema::hasColumn('submissions', 'exercise_version')) {
            Schema::table('submissions', function (Blueprint $table) {
                $table->unsignedInteger('exercise_version')->nullable()->after('prompt_media_url');
            });
        }
        if (! Schema::hasColumn('refunds', 'reference')) {
            Schema::table('refunds', function (Blueprint $table) {
                $table->string('reference', 191)->nullable()->after('status');
            });
        }
        if (Schema::hasTable('submissions') && ! Schema::hasIndex('submissions', ['cycle_id'])) {
            Schema::table('submissions', function (Blueprint $table) {
                $table->index('cycle_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('submissions', 'cycle_id')) {
            Schema::table('submissions', function (Blueprint $table) {
                $table->dropForeign(['cycle_id']);
                $table->dropColumn('cycle_id');
            });
        }
        foreach (['prompt_media_url', 'exercise_version'] as $column) {
            if (Schema::hasColumn('submissions', $column)) {
                Schema::table('submissions', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
        if (Schema::hasColumn('refunds', 'reference')) {
            Schema::table('refunds', function (Blueprint $table) {
                $table->dropColumn('reference');
            });
        }
    }
};
