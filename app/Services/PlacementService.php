<?php

namespace App\Services;

use App\Models\PlacementAttempt;
use App\Models\PlacementQuestion;
use App\Models\Setting;
use App\Models\User;

class PlacementService
{
    /** @return array{score:float,max:float,percent:float,level:string} */
    public function grade(array $answers, ?User $user, ?string $ip = null): array
    {
        $questions = PlacementQuestion::query()->where('is_active', true)->orderBy('position')->orderBy('id')->get();
        $score = 0.0;
        $max = 0.0;
        $detail = [];
        foreach ($questions as $q) {
            $max += (float) $q->points;
            $given = $answers[$q->id] ?? null;
            if (! is_scalar($given)) {
                $given = null;
            }
            $correct = $given !== null && in_array(
                $this->normalize((string) $given),
                array_map(fn ($alt) => $this->normalize($alt), explode('|', (string) $q->correct_answer)),
                true
            );
            if ($correct) {
                $score += (float) $q->points;
            }
            $detail[$q->id] = ['given' => $given, 'correct' => $correct];
        }
        $percent = $max > 0 ? round($score / $max * 100, 1) : 0.0;
        $level = $this->levelFor($percent);

        PlacementAttempt::create([
            'user_id' => $user?->id,
            'score' => $score,
            'max_score' => $max,
            'recommended_level' => $level,
            'answers' => $detail,
            'ip_address' => $ip,
        ]);

        if ($user) {
            $user->update(['cefr_level' => $level]);
        }

        return ['score' => $score, 'max' => $max, 'percent' => $percent, 'level' => $level];
    }

    public function levelFor(float $percent): string
    {
        $boundaries = config('yazd.placement.boundaries');
        $custom = Setting::get('placement_boundaries');
        if ($custom) {
            $decoded = json_decode($custom, true);
            if (is_array($decoded) && $decoded) {
                $levels = config('yazd.levels');
                $valid = [];
                foreach ($decoded as $level => $min) {
                    if (is_string($level) && in_array($level, $levels, true) && is_numeric($min) && (float) $min >= 0 && (float) $min <= 100) {
                        $valid[$level] = (float) $min;
                    }
                }
                if ($valid) {
                    $boundaries = $valid;
                }
            }
        }
        arsort($boundaries);
        foreach ($boundaries as $level => $min) {
            if ($percent >= $min) {
                return $level;
            }
        }

        return 'B1';
    }

    private function normalize(string $value): string
    {
        return preg_replace('/\s+/', ' ', mb_strtolower(trim($value)));
    }
}
