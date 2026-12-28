<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('enrollments', 'cycle_started_at')) {
            Schema::table('enrollments', function (Blueprint $table) {
                $table->timestamp('cycle_started_at')->nullable();
            });
            DB::table('enrollments')->whereNull('cycle_started_at')->update(['cycle_started_at' => DB::raw('enrolled_at')]);
        }

        // A revoked certificate must stay as a historical row. New issuance creates a new row.
        if (Schema::hasIndex('certificates', ['user_id', 'course_id'], 'unique')) {
            Schema::table('certificates', function (Blueprint $table) {
                $table->dropUnique(['user_id', 'course_id']);
            });
        }
        if (! Schema::hasIndex('certificates', ['user_id', 'course_id'])) {
            Schema::table('certificates', function (Blueprint $table) {
                $table->index(['user_id', 'course_id']);
            });
        }

        if (! Schema::hasColumn('reports', 'open_key')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->string('open_key', 191)->nullable();
            });
        }
        if (! Schema::hasIndex('reports', ['open_key'], 'unique')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->unique('open_key');
            });
        }

        if (! Schema::hasTable('newsletter_consents')) {
            Schema::create('newsletter_consents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('subscriber_id')->constrained('newsletter_subscribers')->cascadeOnDelete();
                $table->string('action', 20);
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();
                $table->index(['subscriber_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('submission_grade_history')) {
            Schema::create('submission_grade_history', function (Blueprint $table) {
                $table->id();
                $table->foreignId('submission_id')->constrained('submissions')->cascadeOnDelete();
                $table->foreignId('graded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->decimal('score', 5, 2)->nullable();
                $table->json('rubric')->nullable();
                $table->longText('feedback')->nullable();
                $table->timestamp('graded_at')->nullable();
                $table->timestamps();
                $table->index(['submission_id', 'created_at']);
            });
        }

        if (! Schema::hasIndex('messages', 'messages_conversation_created_index')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->index(['conversation_id', 'created_at'], 'messages_conversation_created_index');
            });
        }
        if (! Schema::hasIndex('messages', 'messages_unread_index')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->index(['conversation_id', 'sender_id', 'read_at'], 'messages_unread_index');
            });
        }

        if (! Schema::hasIndex('payments', ['gateway', 'authority'], 'unique')) {
            if (Schema::hasIndex('payments', ['authority', 'gateway'])) {
                Schema::table('payments', function (Blueprint $table) {
                    $table->dropIndex(['authority', 'gateway']);
                });
            }
            Schema::table('payments', function (Blueprint $table) {
                $table->unique(['gateway', 'authority']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('payments', ['gateway', 'authority'], 'unique')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropUnique(['gateway', 'authority']);
            });
        }
        if (Schema::hasTable('submission_grade_history')) {
            Schema::dropIfExists('submission_grade_history');
        }
        if (Schema::hasTable('newsletter_consents')) {
            Schema::dropIfExists('newsletter_consents');
        }
        if (Schema::hasIndex('messages', 'messages_conversation_created_index')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->dropIndex('messages_conversation_created_index');
            });
        }
        if (Schema::hasIndex('messages', 'messages_unread_index')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->dropIndex('messages_unread_index');
            });
        }
        if (Schema::hasColumn('reports', 'open_key')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->dropUnique(['open_key']);
                $table->dropColumn('open_key');
            });
        }
        // Certificate and enrollment columns are kept on rollback to preserve history.
    }
};
