<?php

namespace App\Support;

/** Type-specific validation for assessment questions. */
class QuestionValidator
{
    /**
     * @param  array<string, mixed>  $data  type, question, options (array), correct_answer, points
     * @return array<string, string> field => error message
     */
    public static function errors(array $data): array
    {
        $errors = [];
        $type = (string) ($data['type'] ?? 'multiple_choice');
        if (! in_array($type, ['multiple_choice', 'fill_blank', 'true_false', 'essay', 'audio'], true)) {
            return ['type' => 'Invalid question type.'];
        }
        if (trim((string) ($data['question'] ?? '')) === '') {
            $errors['question'] = 'Question text is required.';
        }
        $points = $data['points'] ?? 1;
        if (! is_numeric($points) || (int) $points < 1 || (int) $points > 100) {
            $errors['points'] = 'Points must be a positive number.';
        }
        $options = $data['options'] ?? [];
        if (is_string($options)) {
            $options = array_map('trim', preg_split('/\r\n|\r|\n/', $options));
        }
        $options = array_values(array_filter(array_map(fn ($o) => trim((string) $o), (array) $options), fn ($o) => $o !== ''));
        $correct = trim((string) ($data['correct_answer'] ?? ''));

        if ($type === 'multiple_choice') {
            if (count($options) < 2) {
                $errors['options'] = 'Multiple choice questions need at least two options.';
            }
            $lower = array_map('mb_strtolower', $options);
            if (count(array_unique($lower)) !== count($options)) {
                $errors['options'] = 'Options must not be empty or duplicated.';
            }
            if ($correct === '' || ! in_array($correct, $options, true)) {
                $errors['correct_answer'] = 'The correct answer must match one of the options.';
            }
        } elseif ($type === 'true_false') {
            $normalized = self::normalizeTrueFalse($correct);
            if ($normalized === null) {
                $errors['correct_answer'] = 'True/false questions need a valid True or False answer.';
            }
        } elseif ($type === 'fill_blank') {
            $alternatives = self::alternatives($correct);
            if ($alternatives === []) {
                $errors['correct_answer'] = 'Fill-in-the-blank questions need a correct answer.';
            }
        }

        return $errors;
    }

    public static function normalizeTrueFalse(?string $value): ?string
    {
        return match (strtolower(trim((string) $value))) {
            'true', '1' => 'True',
            'false', '0' => 'False',
            default => null,
        };
    }

    /** @return string[] */
    public static function alternatives(string $answer): array
    {
        return array_values(array_filter(array_map(
            fn ($v) => preg_replace('/\s+/', ' ', trim($v)),
            explode('|', $answer)
        ), fn ($v) => $v !== ''));
    }
}
