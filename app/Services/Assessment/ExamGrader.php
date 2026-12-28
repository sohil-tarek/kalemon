<?php

namespace App\Services\Assessment;

use App\Enums\PairSide;
use App\Enums\QuestionType;

/**
 * Grades exam answers and turns them into a score. An answer is all or nothing:
 *
 * - one correct option (multiple_choice, true_false, dropdown, audio_discrimination): `option_id`
 * - multiple_select: `option_ids` = exactly the correct options, in any order
 * - ordering: `option_ids` = all options in the learner's order
 * - matching / drag_drop: `pairs` = every pair, as {first_id, second_id}
 * - voice_recording: null until a person grades it; it stays out of the score until then
 */
class ExamGrader
{
    /**
     * @param  list<array<string, mixed>>  $options  id, is_correct, correct_position, match_key, side
     * @param  array<array-key, mixed>  $answer
     */
    public static function isCorrect(QuestionType $type, array $options, array $answer): ?bool
    {
        return match ($type) {
            QuestionType::VoiceRecording => null,
            QuestionType::MultipleSelect => self::selectIsCorrect($options, self::optionIds($answer)),
            QuestionType::Ordering => self::orderIsCorrect($options, self::optionIds($answer)),
            QuestionType::Matching, QuestionType::DragDrop => self::pairsAreCorrect($options, $answer['pairs'] ?? null),
            default => self::correctIds($options) !== [] && in_array(self::id($answer['option_id'] ?? null), self::correctIds($options), true),
        };
    }

    /**
     * Marks earned ÷ total marks, in percent. Questions that wait for grading (correct = null) are
     * left out; the score is null when nothing else is left to score.
     *
     * @param  iterable<array{mark: int, correct: bool|null}>  $results
     * @return array{score: float|null, earned_marks: int, total_marks: int, pending_count: int}
     */
    public static function score(iterable $results): array
    {
        $earned = 0;
        $total = 0;
        $pending = 0;

        foreach ($results as $result) {
            if ($result['correct'] === null) {
                $pending++;

                continue;
            }

            $total += $result['mark'];
            $earned += $result['correct'] ? $result['mark'] : 0;
        }

        return [
            'score' => match (true) {
                $total > 0 => round($earned / $total * 100, 2),
                $pending > 0 => null,
                default => 0.0,
            },
            'earned_marks' => $earned,
            'total_marks' => $total,
            'pending_count' => $pending,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @param  list<int|null>  $chosen
     */
    private static function selectIsCorrect(array $options, array $chosen): bool
    {
        $correct = self::correctIds($options);
        $chosen = array_values(array_unique($chosen));
        sort($correct);
        sort($chosen);

        return $correct !== [] && $chosen === $correct;
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @param  list<int|null>  $chosen
     */
    private static function orderIsCorrect(array $options, array $chosen): bool
    {
        usort($options, fn (array $a, array $b): int => $a['correct_position'] <=> $b['correct_position']);

        return $options !== [] && $chosen === array_column($options, 'id');
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    private static function pairsAreCorrect(array $options, mixed $pairs): bool
    {
        $expected = [];

        foreach ($options as $option) {
            $expected[$option['match_key']][$option['side']] = $option['id'];
        }

        if ($expected === [] || ! is_array($pairs) || count($pairs) !== count($expected)) {
            return false;
        }

        $secondByFirst = array_column($expected, PairSide::Second->value, PairSide::First->value);
        $matched = [];

        foreach ($pairs as $pair) {
            $first = is_array($pair) ? self::id($pair['first_id'] ?? null) : null;

            if ($first === null || ! isset($secondByFirst[$first]) || $secondByFirst[$first] !== self::id($pair['second_id'] ?? null)) {
                return false;
            }

            $matched[$first] = true;
        }

        return count($matched) === count($expected);
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @return list<int>
     */
    private static function correctIds(array $options): array
    {
        return array_column(array_filter($options, fn (array $option): bool => (bool) $option['is_correct']), 'id');
    }

    /**
     * The chosen ids: `option_ids`, a plain list of ids, or a single `option_id`.
     *
     * @param  array<array-key, mixed>  $answer
     * @return list<int|null>
     */
    private static function optionIds(array $answer): array
    {
        $ids = $answer['option_ids'] ?? (array_is_list($answer) ? $answer : [$answer['option_id'] ?? null]);

        return is_array($ids) ? array_map(self::id(...), array_values($ids)) : [];
    }

    private static function id(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
