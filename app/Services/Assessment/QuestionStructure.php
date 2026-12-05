<?php

namespace App\Services\Assessment;

use App\Enums\QuestionType;

/**
 * What a well-formed question looks like for each type. Returns field => message pairs
 * (empty when the options fit the type).
 *
 * - multiple_choice / audio_discrimination: 2–8 options, exactly one correct
 * - true_false: exactly 2 options, exactly one correct
 * - ordering: 2–10 options, correct_position 1..n, each used once
 * - matching: pairs — every match_key used by exactly two options
 * - voice_recording: no options (graded from the recording)
 */
class QuestionStructure
{
    /**
     * @param  list<array<string, mixed>>  $options
     * @return array<string, string>
     */
    public static function errors(QuestionType $type, array $options): array
    {
        $count = count($options);
        $correct = count(array_filter($options, fn (array $option): bool => (bool) ($option['is_correct'] ?? false)));

        return match ($type) {
            QuestionType::MultipleChoice, QuestionType::AudioDiscrimination => array_filter([
                'options' => $count < 2 || $count > 8 ? __('assessment.options_between', ['min' => 2, 'max' => 8]) : null,
                'options.correct' => $correct !== 1 ? __('assessment.exactly_one_correct') : null,
            ]),
            QuestionType::TrueFalse => array_filter([
                'options' => $count !== 2 ? __('assessment.options_exactly', ['count' => 2]) : null,
                'options.correct' => $correct !== 1 ? __('assessment.exactly_one_correct') : null,
            ]),
            QuestionType::Ordering => self::orderingErrors($options),
            QuestionType::Matching => self::matchingErrors($options),
            QuestionType::VoiceRecording => $count > 0 ? ['options' => __('assessment.no_options')] : [],
        };
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @return array<string, string>
     */
    private static function orderingErrors(array $options): array
    {
        $count = count($options);

        if ($count < 2 || $count > 10) {
            return ['options' => __('assessment.options_between', ['min' => 2, 'max' => 10])];
        }

        $positions = array_map(fn (array $option): ?int => isset($option['correct_position']) ? (int) $option['correct_position'] : null, $options);
        sort($positions);

        return $positions === range(1, $count) ? [] : ['options.correct_position' => __('assessment.positions_sequence', ['count' => $count])];
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @return array<string, string>
     */
    private static function matchingErrors(array $options): array
    {
        $keys = array_map(fn (array $option): string => (string) ($option['match_key'] ?? ''), $options);

        if (count($options) < 4 || in_array('', $keys, true)) {
            return ['options' => __('assessment.matching_pairs')];
        }

        foreach (array_count_values($keys) as $used) {
            if ($used !== 2) {
                return ['options.match_key' => __('assessment.matching_pairs')];
            }
        }

        return [];
    }
}
