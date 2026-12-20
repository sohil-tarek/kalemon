<?php

namespace App\Services\Assessment;

use App\Enums\PairSide;
use App\Enums\QuestionType;

/**
 * What a well-formed question looks like for each type. Returns field => message pairs
 * (empty when the question fits its type).
 *
 * - every option has text or an image (media)
 * - multiple_choice / audio_discrimination: 2–10 options, exactly one correct
 * - multiple_select: 2–10 options, at least one correct and not all of them
 * - true_false: exactly 2 options, exactly one correct
 * - dropdown: 2–10 options, exactly one correct; the prompt holds the blank ___ exactly once
 * - ordering: 2–10 options, correct_position 1..n, each used once
 * - matching / drag_drop: 2–5 pairs; each match_key is used by exactly one first and one second option
 * - voice_recording: no options (graded from the recording)
 */
class QuestionStructure
{
    public const BLANK = '___';

    public const MAX_OPTIONS = 10;

    public const MAX_PAIRS = 5;

    /**
     * @param  list<array<string, mixed>>  $options
     * @return array<string, string>
     */
    public static function errors(QuestionType $type, array $options, ?string $prompt = null): array
    {
        $count = count($options);
        $correct = count(array_filter($options, fn (array $option): bool => (bool) ($option['is_correct'] ?? false)));

        $errors = match ($type) {
            QuestionType::MultipleChoice, QuestionType::AudioDiscrimination => array_filter([
                'options' => self::countError($count, 2, self::MAX_OPTIONS),
                'options.correct' => $correct !== 1 ? __('assessment.exactly_one_correct') : null,
            ]),
            QuestionType::MultipleSelect => array_filter([
                'options' => self::countError($count, 2, self::MAX_OPTIONS),
                'options.correct' => $correct < 1 || $correct >= $count ? __('assessment.some_correct') : null,
            ]),
            QuestionType::TrueFalse => array_filter([
                'options' => $count !== 2 ? __('assessment.options_exactly', ['count' => 2]) : null,
                'options.correct' => $correct !== 1 ? __('assessment.exactly_one_correct') : null,
            ]),
            QuestionType::Dropdown => array_filter([
                'prompt' => substr_count((string) $prompt, self::BLANK) !== 1 ? __('assessment.dropdown_blank', ['blank' => self::BLANK]) : null,
                'options' => self::countError($count, 2, self::MAX_OPTIONS),
                'options.correct' => $correct !== 1 ? __('assessment.exactly_one_correct') : null,
            ]),
            QuestionType::Ordering => self::orderingErrors($options),
            QuestionType::Matching, QuestionType::DragDrop => self::pairErrors($options),
            QuestionType::VoiceRecording => $count > 0 ? ['options' => __('assessment.no_options')] : [],
        };

        if (! isset($errors['options']) && self::hasEmptyOption($options)) {
            $errors['options.content'] = __('assessment.option_content');
        }

        return $errors;
    }

    private static function countError(int $count, int $min, int $max): ?string
    {
        return $count < $min || $count > $max ? __('assessment.options_between', ['min' => $min, 'max' => $max]) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    private static function hasEmptyOption(array $options): bool
    {
        foreach ($options as $option) {
            if (trim((string) ($option['text'] ?? '')) === '' && empty($option['media_id'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @return array<string, string>
     */
    private static function orderingErrors(array $options): array
    {
        $count = count($options);

        if ($error = self::countError($count, 2, self::MAX_OPTIONS)) {
            return ['options' => $error];
        }

        $positions = array_map(fn (array $option): ?int => isset($option['correct_position']) ? (int) $option['correct_position'] : null, $options);
        sort($positions);

        return $positions === range(1, $count) ? [] : ['options.correct_position' => __('assessment.positions_sequence', ['count' => $count])];
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @return array<string, string>
     */
    private static function pairErrors(array $options): array
    {
        $pairs = [];

        foreach ($options as $option) {
            $key = (string) ($option['match_key'] ?? '');
            $side = PairSide::tryFrom((string) ($option['side'] ?? ''));

            if ($key === '' || $side === null) {
                return ['options' => __('assessment.matching_pairs')];
            }

            $pairs[$key][] = $side;
        }

        if (count($pairs) < 2 || count($pairs) > self::MAX_PAIRS) {
            return ['options' => __('assessment.pairs_between', ['min' => 2, 'max' => self::MAX_PAIRS])];
        }

        foreach ($pairs as $sides) {
            if (count($sides) !== 2 || $sides[0] === $sides[1]) {
                return ['options.match_key' => __('assessment.matching_pairs')];
            }
        }

        return [];
    }
}
