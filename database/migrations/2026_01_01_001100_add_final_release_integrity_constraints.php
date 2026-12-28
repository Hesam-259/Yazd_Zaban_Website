<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Safe forward migration:
 * - adds question order storage for deterministic randomized attempts;
 * - adds foreign keys only on engines that support ALTER TABLE constraints
 *   and only when no orphan rows exist. Orphans are reported, never deleted.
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

        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $relations = [
            ['resources', 'course_id', 'courses', true],
            ['class_bookings', 'order_id', 'orders', true],
            ['discussion_registrations', 'order_id', 'orders', true],
        ];

        foreach ($relations as [$table, $column, $target, $nullable]) {
            $orphans = DB::table($table)
                ->whereNotNull($column)
                ->whereNotIn($column, DB::table($target)->select('id'))
                ->count();

            if ($orphans > 0) {
                Log::warning('migration.foreign_key_skipped_orphans', [
                    'table' => $table, 'column' => $column, 'orphans' => $orphans,
                ]);

                continue;
            }

            try {
                Schema::table($table, function (Blueprint $blueprint) use ($column, $target, $nullable) {
                    $foreign = $blueprint->foreign($column)->references('id')->on($target);
                    $nullable ? $foreign->nullOnDelete() : $foreign->restrictOnDelete();
                });
            } catch (Throwable $e) {
                Log::warning('migration.foreign_key_skipped', [
                    'table' => $table, 'column' => $column, 'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('exercise_attempts', 'question_order')) {
            Schema::table('exercise_attempts', function (Blueprint $table) {
                $table->dropColumn('question_order');
            });
        }
    }
};
