<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backward-compatible additions: nullable columns and one new table.
 * Existing rows keep their current behaviour through sensible defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resources', function (Blueprint $table) {
            $table->unsignedBigInteger('course_id')->nullable()->index();
        });

        Schema::table('lesson_progress', function (Blueprint $table) {
            $table->timestamp('last_activity_at')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->index();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable();
            $table->index(['authority', 'gateway']);
        });

        Schema::table('coupons', function (Blueprint $table) {
            $table->unsignedInteger('max_uses_per_user')->nullable()->default(1);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->timestamp('processed_at')->nullable();
        });

        Schema::table('class_bookings', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->index();
        });

        Schema::table('discussion_registrations', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->index();
        });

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

    public function down(): void
    {
        Schema::dropIfExists('coupon_reservations');

        Schema::table('discussion_registrations', function (Blueprint $table) {
            $table->dropColumn('order_id');
        });
        Schema::table('class_bookings', function (Blueprint $table) {
            $table->dropColumn('order_id');
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn('processed_at');
        });
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('max_uses_per_user');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['authority', 'gateway']);
            $table->dropColumn('expires_at');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
        Schema::table('lesson_progress', function (Blueprint $table) {
            $table->dropColumn('last_activity_at');
        });
        Schema::table('resources', function (Blueprint $table) {
            $table->dropColumn('course_id');
        });
    }
};
