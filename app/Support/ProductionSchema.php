<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Shared, idempotent production schema and history reconciliation.
 * Used by 001600 (fresh installs) and 001700 (upgrades that already ran 001600).
 * It never deletes academic or financial history.
 */
class ProductionSchema
{
    public static function ensure(): void
    {
        self::ensureColumns();
        self::ensurePaymentStatusWidth();
        self::ensureCertificateHistoryIndexes();
        self::ensureLessonProgressIndexes();
        self::backfillCycles();
        self::ensureCertificateCycleUnique();
        self::ensureForeignKeys();
        self::recoverVerifyingRows();
    }

    public static function driver(): string
    {
        return (string) DB::connection()->getDriverName();
    }

    private static function isSqlite(): bool
    {
        return self::driver() === 'sqlite';
    }

    private static function ensureColumns(): void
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
                $table->string('curriculum_version', 64)->nullable();
                $table->json('required_lesson_ids')->nullable();
                $table->json('required_exercise_ids')->nullable();
                $table->json('completion_policy')->nullable();
                $table->unsignedTinyInteger('completion_min_watch_percent')->nullable();
                $table->boolean('completion_require_exercises')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'course_id', 'status']);
                $table->index(['enrollment_id', 'started_at']);
            });
        }

        $cycleColumns = [
            'curriculum_version' => fn (Blueprint $table) => $table->string('curriculum_version', 64)->nullable(),
            'required_lesson_ids' => fn (Blueprint $table) => $table->json('required_lesson_ids')->nullable(),
            'required_exercise_ids' => fn (Blueprint $table) => $table->json('required_exercise_ids')->nullable(),
            'completion_policy' => fn (Blueprint $table) => $table->json('completion_policy')->nullable(),
            'completion_min_watch_percent' => fn (Blueprint $table) => $table->unsignedTinyInteger('completion_min_watch_percent')->nullable(),
            'completion_require_exercises' => fn (Blueprint $table) => $table->boolean('completion_require_exercises')->nullable(),
        ];
        foreach ($cycleColumns as $column => $definition) {
            if (! Schema::hasColumn('enrollment_cycles', $column)) {
                Schema::table('enrollment_cycles', fn (Blueprint $table) => $definition($table));
            }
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
                $table->unsignedBigInteger('verification_lease_token')->default(0);
            });
        }
        foreach ([
            'verification_attempts' => fn (Blueprint $t) => $t->unsignedSmallInteger('verification_attempts')->default(0),
            'verification_next_attempt_at' => fn (Blueprint $t) => $t->timestamp('verification_next_attempt_at')->nullable(),
            'verification_lease_expires_at' => fn (Blueprint $t) => $t->timestamp('verification_lease_expires_at')->nullable(),
            'verification_lease_token' => fn (Blueprint $t) => $t->unsignedBigInteger('verification_lease_token')->default(0),
        ] as $column => $definition) {
            if (! Schema::hasColumn('payments', $column)) {
                Schema::table('payments', fn (Blueprint $table) => $definition($table));
            }
        }
        if (! Schema::hasIndex('payments', 'payments_verification_recovery_index')
            && ! Schema::hasIndex('payments', ['status', 'verification_lease_expires_at'])) {
            Schema::table('payments', function (Blueprint $table) {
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
                $table->timestamp('delivery_claimed_at')->nullable();
                $table->string('delivery_claim_token', 64)->nullable();
            });
        }
        if (! Schema::hasColumn('otp_codes', 'delivery_claimed_at')) {
            Schema::table('otp_codes', function (Blueprint $table) {
                $table->timestamp('delivery_claimed_at')->nullable();
                $table->string('delivery_claim_token', 64)->nullable();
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
    }

    /** MySQL/MariaDB enforce string length; legacy payments.status is too short for reconciliation_required. */
    private static function ensurePaymentStatusWidth(): void
    {
        if (self::isSqlite()) {
            return;
        }
        $row = DB::selectOne(
            "select CHARACTER_MAXIMUM_LENGTH as len from information_schema.COLUMNS where TABLE_SCHEMA = ? and TABLE_NAME = 'payments' and COLUMN_NAME = 'status'",
            [DB::connection()->getDatabaseName()]
        );
        if ($row && (int) $row->len > 0 && (int) $row->len < 22) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('status', 40)->default('initializing')->change();
            });
        }
    }

    /** Add the replacement user_id index before removing the old unique index (MySQL FK dependency). */
    public static function ensureCertificateHistoryIndexes(): void
    {
        if (! Schema::hasIndex('certificates', 'certificates_user_id_index') && ! Schema::hasIndex('certificates', ['user_id'])) {
            Schema::table('certificates', function (Blueprint $table) {
                $table->index('user_id', 'certificates_user_id_index');
            });
        }
        if (Schema::hasIndex('certificates', ['user_id', 'course_id'], 'unique')) {
            Schema::table('certificates', function (Blueprint $table) {
                $table->dropUnique(['user_id', 'course_id']);
            });
        }
        if (! Schema::hasIndex('certificates', 'certificates_user_id_course_id_index') && ! Schema::hasIndex('certificates', ['user_id', 'course_id'])) {
            Schema::table('certificates', function (Blueprint $table) {
                $table->index(['user_id', 'course_id'], 'certificates_user_id_course_id_index');
            });
        }
    }

    /** Create the cycle-scoped unique index first so MySQL can keep the user_id foreign key. */
    private static function ensureLessonProgressIndexes(): void
    {
        if (! Schema::hasIndex('lesson_progress', ['user_id', 'lesson_id', 'cycle_id'], 'unique')) {
            Schema::table('lesson_progress', function (Blueprint $table) {
                $table->unique(['user_id', 'lesson_id', 'cycle_id']);
            });
        }
        if (Schema::hasIndex('lesson_progress', ['user_id', 'lesson_id'], 'unique')) {
            Schema::table('lesson_progress', function (Blueprint $table) {
                $table->dropUnique(['user_id', 'lesson_id']);
            });
        }
    }

    private static function courseSnapshot(int $courseId): array
    {
        $course = DB::table('courses')->where('id', $courseId)->first();
        $lessons = DB::table('lessons')->where('course_id', $courseId)->orderBy('id')->get(['id', 'duration_minutes']);
        $lessonIds = $lessons->pluck('id')->map(fn ($id) => (int) $id)->all();
        $durations = [];
        foreach ($lessons as $lesson) {
            $durations[(string) $lesson->id] = max(0, (int) $lesson->duration_minutes * 60);
        }
        $exerciseIds = DB::table('exercises')->where('course_id', $courseId)->where('is_published', true)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $watch = (int) ($course->completion_min_watch_percent ?? 80);
        $require = (bool) ($course->completion_require_exercises ?? false);
        $policy = [
            'completion_min_watch_percent' => $watch,
            'completion_require_exercises' => $require,
            'certificate_enabled' => (bool) ($course->certificate_enabled ?? true),
            'lesson_durations' => $durations,
        ];
        $version = hash('sha256', json_encode([
            'lessons' => $lessonIds,
            'exercises' => $exerciseIds,
            'policy' => $policy,
        ]));

        return [
            'curriculum_version' => $version,
            'required_lesson_ids' => json_encode($lessonIds),
            'required_exercise_ids' => json_encode($exerciseIds),
            'completion_policy' => json_encode($policy),
            'completion_min_watch_percent' => $watch,
            'completion_require_exercises' => $require,
        ];
    }

    /** Resumable reconciliation based on actual unmapped rows, in bounded chunks. */
    public static function backfillCycles(): void
    {
        if (! Schema::hasTable('enrollment_cycles')) {
            return;
        }

        DB::table('enrollments')->orderBy('id')->chunkById(200, function ($enrollments) {
            foreach ($enrollments as $row) {
                DB::transaction(function () use ($row) {
                    $enrollment = DB::table('enrollments')->where('id', $row->id)->first();
                    if (! $enrollment) {
                        return;
                    }
                    $startedAt = $enrollment->cycle_started_at ?? $enrollment->enrolled_at ?? $enrollment->created_at ?? now();
                    $cycle = null;
                    if ($enrollment->current_cycle_id) {
                        $cycle = DB::table('enrollment_cycles')
                            ->where('id', $enrollment->current_cycle_id)
                            ->where('enrollment_id', $enrollment->id)
                            ->first();
                    }
                    if (! $cycle) {
                        $cycle = DB::table('enrollment_cycles')->where('enrollment_id', $enrollment->id)->orderByDesc('id')->first();
                        if ($cycle) {
                            DB::table('enrollments')->where('id', $enrollment->id)->update(['current_cycle_id' => $cycle->id]);
                        } else {
                            $status = $enrollment->status === 'active' ? 'active' : ($enrollment->status === 'revoked' ? 'revoked' : 'closed');
                            $snapshot = self::courseSnapshot((int) $enrollment->course_id);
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
                            ] + $snapshot);
                            DB::table('enrollments')->where('id', $enrollment->id)->update(['current_cycle_id' => $cycleId]);
                            $cycle = DB::table('enrollment_cycles')->where('id', $cycleId)->first();
                        }
                    }
                    if ($cycle) {
                        $snapshot = self::courseSnapshot((int) $enrollment->course_id);
                        $missing = [];
                        foreach ($snapshot as $column => $value) {
                            if ($cycle->{$column} === null || $cycle->{$column} === '') {
                                $missing[$column] = $value;
                            }
                        }
                        if ($missing !== []) {
                            DB::table('enrollment_cycles')->where('id', $cycle->id)->update($missing + ['updated_at' => now()]);
                            $cycle = DB::table('enrollment_cycles')->where('id', $cycle->id)->first();
                        }
                    }

                    $cycleId = (int) $cycle->id;
                    $cycleStartedAt = $cycle->started_at ?? $startedAt;
                    $legacy = DB::table('enrollment_cycles')
                        ->where('enrollment_id', $enrollment->id)
                        ->where('id', '!=', $cycleId)
                        ->where('status', 'closed')
                        ->orderBy('id')
                        ->first();
                    $legacyCycle = function () use (&$legacy, $enrollment, $cycleStartedAt) {
                        if ($legacy) {
                            return (int) $legacy->id;
                        }
                        $snapshot = self::courseSnapshot((int) $enrollment->course_id);
                        $legacyId = DB::table('enrollment_cycles')->insertGetId([
                            'enrollment_id' => $enrollment->id,
                            'user_id' => $enrollment->user_id,
                            'course_id' => $enrollment->course_id,
                            'source' => $enrollment->source ?? 'free',
                            'status' => 'closed',
                            'started_at' => $enrollment->enrolled_at ?? $enrollment->created_at ?? now(),
                            'ended_at' => $cycleStartedAt,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ] + $snapshot);
                        $legacy = DB::table('enrollment_cycles')->where('id', $legacyId)->first();

                        return (int) $legacyId;
                    };

                    DB::table('lesson_progress')
                        ->where('user_id', $enrollment->user_id)
                        ->where('course_id', $enrollment->course_id)
                        ->whereNull('cycle_id')
                        ->orderBy('id')
                        ->chunkById(500, function ($rows) use ($legacyCycle, $cycleId, $cycleStartedAt) {
                            foreach ($rows as $progress) {
                                $stamp = $progress->completed_at ?? $progress->last_activity_at ?? $progress->updated_at ?? $progress->created_at;
                                $target = ($stamp && $stamp < $cycleStartedAt) ? $legacyCycle() : $cycleId;
                                DB::table('lesson_progress')->where('id', $progress->id)->whereNull('cycle_id')->update(['cycle_id' => $target]);
                            }
                        });

                    DB::table('exercise_attempts')
                        ->where('user_id', $enrollment->user_id)
                        ->whereNull('cycle_id')
                        ->whereIn('exercise_id', DB::table('exercises')->where('course_id', $enrollment->course_id)->select('id'))
                        ->orderBy('id')
                        ->chunkById(500, function ($rows) use ($legacyCycle, $cycleId, $cycleStartedAt) {
                            foreach ($rows as $attempt) {
                                $stamp = $attempt->submitted_at ?? $attempt->started_at ?? $attempt->updated_at ?? $attempt->created_at;
                                $target = ($stamp && $stamp < $cycleStartedAt) ? $legacyCycle() : $cycleId;
                                DB::table('exercise_attempts')->where('id', $attempt->id)->whereNull('cycle_id')->update(['cycle_id' => $target]);
                            }
                        });

                    DB::table('certificates')
                        ->where('user_id', $enrollment->user_id)
                        ->where('course_id', $enrollment->course_id)
                        ->whereNull('cycle_id')
                        ->orderBy('id')
                        ->chunkById(500, function ($rows) use ($legacyCycle, $cycleId, $cycleStartedAt) {
                            foreach ($rows as $certificate) {
                                $stamp = $certificate->issued_at;
                                $target = ($stamp && $stamp < $cycleStartedAt) ? $legacyCycle() : $cycleId;
                                DB::table('certificates')->where('id', $certificate->id)->whereNull('cycle_id')->update(['cycle_id' => $target]);
                            }
                        });
                });
            }
        });
    }

    private static function ensureCertificateCycleUnique(): void
    {
        if (Schema::hasIndex('certificates', ['cycle_id'], 'unique')) {
            return;
        }
        $duplicates = DB::table('certificates')
            ->whereNotNull('cycle_id')
            ->select('cycle_id', DB::raw('COUNT(*) as c'))
            ->groupBy('cycle_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('cycle_id');
        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Cannot add one-certificate-per-cycle constraint. Duplicate cycles: '.$duplicates->implode(', ').'. Resolve manually without deleting history.');
        }
        Schema::table('certificates', function (Blueprint $table) {
            $table->unique('cycle_id', 'certificates_cycle_id_unique');
        });
    }

    private static function hasForeignKey(string $table, string $name): bool
    {
        if (self::isSqlite()) {
            return Schema::hasForeignKey($table, $name);
        }
        $row = DB::selectOne(
            "select count(*) as c from information_schema.TABLE_CONSTRAINTS where CONSTRAINT_SCHEMA = ? and TABLE_NAME = ? and CONSTRAINT_NAME = ? and CONSTRAINT_TYPE = 'FOREIGN KEY'",
            [DB::connection()->getDatabaseName(), $table, $name]
        );

        return (int) ($row->c ?? 0) > 0;
    }

    private static function ensureForeignKey(string $table, string $column, string $target, string $onDelete): void
    {
        $name = $table.'_'.$column.'_foreign';
        if (self::isSqlite() || self::hasForeignKey($table, $name)) {
            return;
        }
        Schema::table($table, function (Blueprint $blueprint) use ($column, $target, $name, $onDelete) {
            $foreign = $blueprint->foreign($column, $name)->references('id')->on($target);
            if ($onDelete === 'cascade') {
                $foreign->cascadeOnDelete();
            } elseif ($onDelete === 'restrict') {
                $foreign->restrictOnDelete();
            } else {
                $foreign->nullOnDelete();
            }
        });
    }

    private static function ensureForeignKeys(): void
    {
        if (self::isSqlite()) {
            return;
        }
        // Clear any broken legacy references before adding constraints so a partial migration can resume.
        DB::table('enrollment_cycles')->whereNotNull('order_id')->whereNotExists(function ($q) {
            $q->select(DB::raw(1))->from('orders')->whereColumn('orders.id', 'enrollment_cycles.order_id');
        })->update(['order_id' => null]);
        DB::table('enrollments')->whereNotNull('current_cycle_id')->whereNotExists(function ($q) {
            $q->select(DB::raw(1))->from('enrollment_cycles')->whereColumn('enrollment_cycles.id', 'enrollments.current_cycle_id');
        })->update(['current_cycle_id' => null]);
        foreach (['lesson_progress', 'exercise_attempts', 'certificates'] as $table) {
            DB::table($table)->whereNotNull('cycle_id')->whereNotExists(function ($q) use ($table) {
                $q->select(DB::raw(1))->from('enrollment_cycles')->whereColumn('enrollment_cycles.id', $table.'.cycle_id');
            })->update(['cycle_id' => null]);
        }
        self::ensureForeignKey('enrollment_cycles', 'enrollment_id', 'enrollments', 'cascade');
        self::ensureForeignKey('enrollment_cycles', 'user_id', 'users', 'cascade');
        self::ensureForeignKey('enrollment_cycles', 'course_id', 'courses', 'cascade');
        self::ensureForeignKey('enrollment_cycles', 'order_id', 'orders', 'set null');
        self::ensureForeignKey('enrollments', 'current_cycle_id', 'enrollment_cycles', 'set null');
        self::ensureForeignKey('lesson_progress', 'cycle_id', 'enrollment_cycles', 'set null');
        self::ensureForeignKey('exercise_attempts', 'cycle_id', 'enrollment_cycles', 'set null');
        self::ensureForeignKey('certificates', 'cycle_id', 'enrollment_cycles', 'set null');
    }

    private static function recoverVerifyingRows(): void
    {
        DB::table('payments')->where('status', 'verifying')->whereNull('verification_started_at')->update([
            'verification_started_at' => DB::raw('updated_at'),
            'verification_lease_expires_at' => DB::raw('updated_at'),
            'verification_attempts' => DB::raw('CASE WHEN verification_attempts < 1 THEN 1 ELSE verification_attempts END'),
        ]);
    }

    /** @return array{enrollments_without_cycle:int,unmapped_progress:int,unmapped_attempts:int,unmapped_certificates:int,broken_cycle_links:int,duplicate_certificate_cycles:int} */
    public static function audit(): array
    {
        $enrollmentsWithout = DB::table('enrollments')->whereNull('current_cycle_id')->count();
        $broken = DB::table('enrollments')
            ->leftJoin('enrollment_cycles', 'enrollments.current_cycle_id', '=', 'enrollment_cycles.id')
            ->whereNotNull('enrollments.current_cycle_id')
            ->whereNull('enrollment_cycles.id')
            ->count();
        $unmappedProgress = DB::table('lesson_progress')
            ->join('lessons', 'lessons.id', '=', 'lesson_progress.lesson_id')
            ->whereNull('lesson_progress.cycle_id')
            ->where('lessons.is_free_preview', false)
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('enrollments')
                    ->whereColumn('enrollments.user_id', 'lesson_progress.user_id')
                    ->whereColumn('enrollments.course_id', 'lesson_progress.course_id');
            })
            ->count();
        $unmappedAttempts = DB::table('exercise_attempts')
            ->whereNull('cycle_id')
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('exercises')
                    ->join('enrollments', 'enrollments.course_id', '=', 'exercises.course_id')
                    ->whereColumn('exercises.id', 'exercise_attempts.exercise_id')
                    ->whereColumn('enrollments.user_id', 'exercise_attempts.user_id');
            })
            ->count();
        $unmappedCertificates = DB::table('certificates')->whereNull('cycle_id')->count();
        $duplicateCertificates = DB::table('certificates')
            ->whereNotNull('cycle_id')
            ->select('cycle_id', DB::raw('COUNT(*) as c'))
            ->groupBy('cycle_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        return [
            'enrollments_without_cycle' => $enrollmentsWithout,
            'unmapped_progress' => $unmappedProgress,
            'unmapped_attempts' => $unmappedAttempts,
            'unmapped_certificates' => $unmappedCertificates,
            'broken_cycle_links' => $broken,
            'duplicate_certificate_cycles' => $duplicateCertificates,
        ];
    }
}
