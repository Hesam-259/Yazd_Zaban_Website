<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Forward-safe schema for enrollment cycles, immutable attempt snapshots,
 * recoverable payment verification and durable OTP delivery.
 * Existing rows are mapped to cycles; no academic history is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('enrollment_cycles')) {
            Schema::create('enrollment_cycles', function (Blueprint $table) {
                $table->id();
                $table->foreignId('enrollment_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('course_id')->constrained()->cascadeOnDelete();
                $table->string('source', 20)->default('free');
                $table->string('status', 20)->default('active')->index();
                $table->timestamp('started_at');
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->timestamps();
                $table->index(['user_id', 'course_id', 'status']);
                $table->index(['enrollment_id', 'started_at']);
            });
        }

        if (! Schema::hasColumn('enrollments', 'current_cycle_id')) {
            Schema::table('enrollments', function (Blueprint $table) {
                $table->unsignedBigInteger('current_cycle_id')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('lesson_progress', 'cycle_id')) {
            Schema::table('lesson_progress', function (Blueprint $table) {
                $table->unsignedBigInteger('cycle_id')->nullable()->index();
            });
        }
        if (! Schema::hasColumn('exercise_attempts', 'cycle_id')) {
            Schema::table('exercise_attempts', function (Blueprint $table) {
                $table->unsignedBigInteger('cycle_id')->nullable()->index();
            });
        }
        if (! Schema::hasColumn('certificates', 'cycle_id')) {
            Schema::table('certificates', function (Blueprint $table) {
                $table->unsignedBigInteger('cycle_id')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('exercise_attempts', 'question_snapshot')) {
            Schema::table('exercise_attempts', function (Blueprint $table) {
                $table->longText('question_snapshot')->nullable();
            });
        }
        if (! Schema::hasColumn('exercise_attempts', 'exercise_snapshot')) {
            Schema::table('exercise_attempts', function (Blueprint $table) {
                $table->longText('exercise_snapshot')->nullable();
            });
        }
        if (! Schema::hasColumn('exercise_attempts', 'content_version')) {
            Schema::table('exercise_attempts', function (Blueprint $table) {
                $table->unsignedInteger('content_version')->default(1);
            });
        }
        if (! Schema::hasColumn('exercises', 'content_version')) {
            Schema::table('exercises', function (Blueprint $table) {
                $table->unsignedInteger('content_version')->default(1);
            });
        }

        if (! Schema::hasColumn('payments', 'verification_started_at')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->timestamp('verification_started_at')->nullable();
                $table->unsignedSmallInteger('verification_attempts')->default(0);
                $table->timestamp('verification_next_attempt_at')->nullable();
                $table->timestamp('verification_lease_expires_at')->nullable();
                $table->index(['status', 'verification_lease_expires_at'], 'payments_verification_recovery_index');
            });
        }

        if (! Schema::hasColumn('otp_codes', 'delivery_status')) {
            Schema::table('otp_codes', function (Blueprint $table) {
                $table->string('delivery_status', 20)->default('pending')->index();
                $table->text('delivery_payload')->nullable();
                $table->unsignedTinyInteger('delivery_attempts')->default(0);
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('next_delivery_at')->nullable();
                $table->text('last_delivery_error')->nullable();
            });
        }

        if (! Schema::hasIndex('community_replies', 'community_replies_thread_index')
            && ! Schema::hasIndex('community_replies', ['post_id', 'status', 'created_at'])) {
            Schema::table('community_replies', function (Blueprint $table) {
                $table->index(['post_id', 'status', 'created_at'], 'community_replies_thread_index');
            });
        }
        if (! Schema::hasIndex('orders', 'orders_user_item_index')
            && ! Schema::hasIndex('orders', ['user_id', 'orderable_type', 'orderable_id'])) {
            Schema::table('orders', function (Blueprint $table) {
                $table->index(['user_id', 'orderable_type', 'orderable_id'], 'orders_user_item_index');
            });
        }

        // Map existing enrollments and academic history to explicit cycles.
        if (Schema::hasTable('enrollment_cycles')) {
            $enrollments = DB::table('enrollments')->orderBy('id')->get();
            foreach ($enrollments as $enrollment) {
                if ($enrollment->current_cycle_id) {
                    continue;
                }
                $startedAt = $enrollment->cycle_started_at ?? $enrollment->enrolled_at ?? now();
                $status = $enrollment->status === 'active' ? 'active' : ($enrollment->status === 'revoked' ? 'revoked' : 'closed');
                $cycleId = DB::table('enrollment_cycles')->insertGetId([
                    'enrollment_id' => $enrollment->id,
                    'user_id' => $enrollment->user_id,
                    'course_id' => $enrollment->course_id,
                    'source' => $enrollment->source ?? 'free',
                    'status' => $status,
                    'started_at' => $startedAt,
                    'completed_at' => $enrollment->completed_at,
                    'ended_at' => $status === 'active' ? null : ($enrollment->updated_at ?? now()),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('enrollments')->where('id', $enrollment->id)->update(['current_cycle_id' => $cycleId]);

                $legacy = null;
                $legacyCycle = function () use (&$legacy, $enrollment) {
                    if ($legacy) {
                        return $legacy;
                    }
                    $legacy = DB::table('enrollment_cycles')->insertGetId([
                        'enrollment_id' => $enrollment->id,
                        'user_id' => $enrollment->user_id,
                        'course_id' => $enrollment->course_id,
                        'source' => $enrollment->source ?? 'free',
                        'status' => 'closed',
                        'started_at' => $enrollment->enrolled_at ?? $enrollment->created_at ?? now(),
                        'ended_at' => $enrollment->cycle_started_at ?? $startedAt,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    return $legacy;
                };

                $progress = DB::table('lesson_progress')
                    ->where('user_id', $enrollment->user_id)
                    ->where('course_id', $enrollment->course_id)
                    ->whereNull('cycle_id')
                    ->get();
                foreach ($progress as $row) {
                    $stamp = $row->completed_at ?? $row->last_activity_at ?? $row->updated_at ?? $row->created_at;
                    $cycle = ($stamp && $stamp < $startedAt) ? $legacyCycle() : $cycleId;
                    DB::table('lesson_progress')->where('id', $row->id)->update(['cycle_id' => $cycle]);
                }

                $attempts = DB::table('exercise_attempts')
                    ->where('user_id', $enrollment->user_id)
                    ->whereNull('cycle_id')
                    ->whereIn('exercise_id', DB::table('exercises')->where('course_id', $enrollment->course_id)->select('id'))
                    ->get();
                foreach ($attempts as $row) {
                    $stamp = $row->submitted_at ?? $row->started_at ?? $row->updated_at ?? $row->created_at;
                    $cycle = ($stamp && $stamp < $startedAt) ? $legacyCycle() : $cycleId;
                    DB::table('exercise_attempts')->where('id', $row->id)->update(['cycle_id' => $cycle]);
                }

                $certificates = DB::table('certificates')
                    ->where('user_id', $enrollment->user_id)
                    ->where('course_id', $enrollment->course_id)
                    ->whereNull('cycle_id')
                    ->get();
                foreach ($certificates as $row) {
                    $cycle = ($row->issued_at && $row->issued_at < $startedAt) ? $legacyCycle() : $cycleId;
                    DB::table('certificates')->where('id', $row->id)->update(['cycle_id' => $cycle]);
                }
            }
        }

        // Progress now belongs to a specific cycle. Preview rows have NULL cycle_id.
        if (Schema::hasIndex('lesson_progress', ['user_id', 'lesson_id'], 'unique')) {
            Schema::table('lesson_progress', function (Blueprint $table) {
                $table->dropUnique(['user_id', 'lesson_id']);
            });
        }
        if (! Schema::hasIndex('lesson_progress', ['user_id', 'lesson_id', 'cycle_id'], 'unique')) {
            Schema::table('lesson_progress', function (Blueprint $table) {
                $table->unique(['user_id', 'lesson_id', 'cycle_id']);
            });
        }

        // Existing verifying rows get a recovery lease instead of hanging forever.
        DB::table('payments')->where('status', 'verifying')->whereNull('verification_started_at')->update([
            'verification_started_at' => DB::raw('updated_at'),
            'verification_lease_expires_at' => DB::raw('updated_at'),
            'verification_attempts' => DB::raw('CASE WHEN verification_attempts < 1 THEN 1 ELSE verification_attempts END'),
        ]);
    }

    public function down(): void
    {
        // Additive history columns, cycle rows and backfilled links are kept on rollback
        // to avoid data loss. Keeping the full schema also makes a later migrate idempotent.
    }
};
