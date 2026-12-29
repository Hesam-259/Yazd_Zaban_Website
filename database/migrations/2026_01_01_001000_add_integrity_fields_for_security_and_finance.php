<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backward-compatible additions: nullable columns and one new table.
 * Every step checks the actual schema first so MySQL can rerun this migration safely
 * after a partial failure (MySQL DDL commits implicitly).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('resources', 'course_id')) {
            Schema::table('resources', function (Blueprint $table) {
                $table->unsignedBigInteger('course_id')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('lesson_progress', 'last_activity_at')) {
            Schema::table('lesson_progress', function (Blueprint $table) {
                $table->timestamp('last_activity_at')->nullable();
            });
        }

        if (! Schema::hasColumn('orders', 'expires_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('expires_at')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('payments', 'expires_at')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->timestamp('expires_at')->nullable();
            });
        }
        if (! Schema::hasIndex('payments', ['authority', 'gateway'])) {
            Schema::table('payments', function (Blueprint $table) {
                $table->index(['authority', 'gateway']);
            });
        }

        if (! Schema::hasColumn('coupons', 'max_uses_per_user')) {
            Schema::table('coupons', function (Blueprint $table) {
                $table->unsignedInteger('max_uses_per_user')->nullable()->default(1);
            });
        }

        if (! Schema::hasColumn('refunds', 'processed_at')) {
            Schema::table('refunds', function (Blueprint $table) {
                $table->timestamp('processed_at')->nullable();
            });
        }

        if (! Schema::hasColumn('class_bookings', 'order_id')) {
            Schema::table('class_bookings', function (Blueprint $table) {
                $table->unsignedBigInteger('order_id')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('discussion_registrations', 'order_id')) {
            Schema::table('discussion_registrations', function (Blueprint $table) {
                $table->unsignedBigInteger('order_id')->nullable()->index();
            });
        }

        if (! Schema::hasTable('coupon_reservations')) {
            Schema::create('coupon_reservations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
                $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')->nullable();
                $table->timestamp('released_at')->nullable();
                $table->timestamps();
                $table->index(['coupon_id', 'expires_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_reservations');

        foreach ([
            'discussion_registrations' => ['order_id'],
            'class_bookings' => ['order_id'],
            'refunds' => ['processed_at'],
            'coupons' => ['max_uses_per_user'],
            'orders' => ['expires_at'],
            'lesson_progress' => ['last_activity_at'],
            'resources' => ['course_id'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column) {
                        $blueprint->dropColumn($column);
                    });
                }
            }
        }
        if (Schema::hasColumn('payments', 'expires_at')) {
            if (Schema::hasIndex('payments', ['authority', 'gateway'])) {
                Schema::table('payments', function (Blueprint $table) {
                    $table->dropIndex(['authority', 'gateway']);
                });
            }
            Schema::table('payments', function (Blueprint $table) {
                $table->dropColumn('expires_at');
            });
        }
    }
};
