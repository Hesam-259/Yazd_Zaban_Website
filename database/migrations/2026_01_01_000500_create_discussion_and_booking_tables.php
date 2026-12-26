<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discussion_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('slug')->unique();
            $table->longText('description')->nullable();
            $table->string('topic')->nullable();
            $table->string('topic_category', 60)->nullable();
            $table->string('level', 5)->default('B1')->index();
            $table->timestamp('starts_at')->index();
            $table->timestamp('ends_at');
            $table->string('format', 20)->default('online');
            $table->string('meeting_url')->nullable();
            $table->string('location')->nullable();
            $table->unsignedSmallInteger('capacity')->default(8);
            $table->unsignedBigInteger('price')->default(0);
            $table->unsignedBigInteger('sale_price')->nullable();
            $table->timestamp('registration_deadline')->nullable();
            $table->unsignedSmallInteger('cancellation_hours')->default(24);
            $table->string('status', 20)->default('scheduled')->index();
            $table->boolean('is_published')->default(true);
            $table->timestamps();
        });

        Schema::create('discussion_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discussion_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('confirmed');
            $table->string('payment_status', 20)->default('not_required');
            $table->timestamp('booked_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['discussion_session_id', 'user_id']);
        });

        Schema::create('session_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discussion_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('attendance', 20)->default('present');
            $table->text('summary')->nullable();
            $table->text('public_feedback')->nullable();
            $table->text('common_mistakes')->nullable();
            $table->foreignId('follow_up_exercise_id')->nullable()->constrained('exercises')->nullOnDelete();
            $table->text('private_notes')->nullable();
            $table->timestamps();
            $table->unique(['discussion_session_id', 'user_id']);
        });

        Schema::create('class_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $table->string('title');
            $table->string('type', 20)->default('group');
            $table->string('level', 5)->nullable();
            $table->string('format', 20)->default('online');
            $table->timestamp('starts_at')->index();
            $table->timestamp('ends_at');
            $table->unsignedSmallInteger('capacity')->default(1);
            $table->unsignedBigInteger('price')->default(0);
            $table->string('location')->nullable();
            $table->string('meeting_url')->nullable();
            $table->boolean('is_published')->default(true);
            $table->timestamps();
            $table->index(['teacher_id', 'starts_at']);
        });

        Schema::create('class_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_slot_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('confirmed');
            $table->string('payment_status', 20)->default('not_required');
            $table->text('notes')->nullable();
            $table->timestamp('booked_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['class_slot_id', 'user_id']);
        });

        Schema::create('teacher_availabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->time('start_time');
            $table->time('end_time');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_availabilities');
        Schema::dropIfExists('class_bookings');
        Schema::dropIfExists('class_slots');
        Schema::dropIfExists('session_records');
        Schema::dropIfExists('discussion_registrations');
        Schema::dropIfExists('discussion_sessions');
    }
};
