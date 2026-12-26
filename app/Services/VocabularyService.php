<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserVocabulary;
use App\Models\VocabularyReview;
use App\Models\VocabularyWord;

/**
 * Deterministic Leitner-style spaced repetition. No AI involved.
 * Box intervals: 1 day, 3 days, 7 days, 14 days, 30 days.
 */
class VocabularyService
{
    public const INTERVALS = [1, 3, 7, 14, 30];

    public function addWord(User $user, VocabularyWord $word): UserVocabulary
    {
        return UserVocabulary::query()->firstOrCreate(
            ['user_id' => $user->id, 'word_id' => $word->id],
            ['status' => 'learning', 'box' => 1, 'interval_days' => self::INTERVALS[0], 'due_at' => now()],
        );
    }

    public function review(UserVocabulary $entry, bool $correct): UserVocabulary
    {
        $box = (int) $entry->box;
        if ($correct) {
            $box = min(count(self::INTERVALS), $box + 1);
            $interval = self::INTERVALS[$box - 1];
            $entry->correct_count++;
            $entry->status = $box >= 4 ? 'known' : 'learning';
        } else {
            $box = 1;
            $interval = self::INTERVALS[0];
            $entry->wrong_count++;
            $entry->status = 'difficult';
        }

        $entry->box = $box;
        $entry->interval_days = $interval;
        $entry->last_reviewed_at = now();
        $entry->due_at = now()->addDays($interval);
        $entry->save();

        VocabularyReview::create([
            'user_id' => $entry->user_id,
            'user_vocabulary_id' => $entry->id,
            'result' => $correct ? 'correct' : 'wrong',
            'reviewed_at' => now(),
        ]);

        return $entry;
    }
}
