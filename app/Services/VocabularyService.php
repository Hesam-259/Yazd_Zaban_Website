<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserVocabulary;
use App\Models\VocabularyReview;
use App\Models\VocabularyWord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic Leitner-style spaced repetition. No AI involved.
 * Box intervals: 1 day, 3 days, 7 days, 14 days, 30 days.
 */
class VocabularyService
{
    public const INTERVALS = [1, 3, 7, 14, 30];

    public function addWord(User $user, VocabularyWord $word): UserVocabulary
    {
        $word->loadMissing('deck');
        $deck = $word->deck;
        if (! $deck || (! $deck->is_public && ! $user->isAdmin())) {
            throw new AuthorizationException(__('You cannot add words from a private deck.'));
        }

        return DB::transaction(function () use ($user, $word) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $attributes = ['user_id' => $user->id, 'word_id' => $word->id];
            $existing = UserVocabulary::query()->where($attributes)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            try {
                return UserVocabulary::query()->create($attributes + [
                    'status' => 'learning', 'box' => 1, 'interval_days' => self::INTERVALS[0], 'due_at' => now(),
                ]);
            } catch (QueryException) {
                return UserVocabulary::query()->where($attributes)->firstOrFail();
            }
        });
    }

    /** One logical review per due state: the row lock and due check prevent replay and lost updates. */
    public function review(UserVocabulary $entry, bool $correct, ?User $user = null): UserVocabulary
    {
        return DB::transaction(function () use ($entry, $correct, $user) {
            $locked = UserVocabulary::query()->lockForUpdate()->findOrFail($entry->id);
            if ($user && (int) $locked->user_id !== (int) $user->id) {
                throw new AuthorizationException(__('This vocabulary entry belongs to another user.'));
            }
            // Repeated or early submissions are idempotent no-ops. No second review row is created.
            if ($locked->due_at && $locked->due_at->isFuture()) {
                return $locked;
            }

            $box = (int) $locked->box;
            if ($correct) {
                $box = min(count(self::INTERVALS), $box + 1);
                $interval = self::INTERVALS[$box - 1];
                $locked->correct_count = (int) $locked->correct_count + 1;
                $locked->status = $box >= 4 ? 'known' : 'learning';
            } else {
                $box = 1;
                $interval = self::INTERVALS[0];
                $locked->wrong_count = (int) $locked->wrong_count + 1;
                $locked->status = 'difficult';
            }

            $now = now();
            $locked->box = $box;
            $locked->interval_days = $interval;
            $locked->last_reviewed_at = $now;
            $locked->due_at = $now->copy()->addDays($interval);
            $locked->save();

            VocabularyReview::create([
                'user_id' => $locked->user_id,
                'user_vocabulary_id' => $locked->id,
                'result' => $correct ? 'correct' : 'wrong',
                'reviewed_at' => $now,
            ]);

            return $locked;
        });
    }
}
