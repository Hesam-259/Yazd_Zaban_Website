<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vocabulary_decks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('level', 5)->default('B1')->index();
            $table->string('category', 40)->nullable();
            $table->boolean('is_public')->default(true);
            $table->timestamps();
        });

        Schema::create('vocabulary_words', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deck_id')->constrained('vocabulary_decks')->cascadeOnDelete();
            $table->string('word');
            $table->string('phonetic')->nullable();
            $table->string('meaning_fa')->nullable();
            $table->text('definition_en')->nullable();
            $table->text('example_en')->nullable();
            $table->string('synonyms')->nullable();
            $table->string('antonyms')->nullable();
            $table->string('audio_url')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('user_vocabulary', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('word_id')->constrained('vocabulary_words')->cascadeOnDelete();
            $table->string('status', 20)->default('learning');
            $table->unsignedTinyInteger('box')->default(1);
            $table->unsignedSmallInteger('interval_days')->default(1);
            $table->timestamp('due_at')->nullable()->index();
            $table->timestamp('last_reviewed_at')->nullable();
            $table->unsignedInteger('correct_count')->default(0);
            $table->unsignedInteger('wrong_count')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'word_id']);
        });

        Schema::create('vocabulary_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_vocabulary_id')->constrained('user_vocabulary')->cascadeOnDelete();
            $table->string('result', 10);
            $table->timestamp('reviewed_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vocabulary_reviews');
        Schema::dropIfExists('user_vocabulary');
        Schema::dropIfExists('vocabulary_words');
        Schema::dropIfExists('vocabulary_decks');
    }
};
