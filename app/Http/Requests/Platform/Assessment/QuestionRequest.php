<?php

namespace App\Http\Requests\Platform\Assessment;

use App\Enums\MediaKind;
use App\Enums\PairSide;
use App\Enums\QuestionType;
use App\Models\Question;
use App\Services\Assessment\QuestionStructure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Validator;

/**
 * Create (POST) or edit (PATCH) a bank question. The question text is text and/or an image, the
 * explanation (shown after answering) is optional text and/or an image, and the options must fit
 * the question type (QuestionStructure).
 */
class QuestionRequest extends FormRequest
{
    /**
     * Matching / drag-and-drop options sent without a side: the first option of each match key is
     * the first side, the next one the second side.
     */
    protected function prepareForValidation(): void
    {
        /** @var Question|null $current */
        $current = $this->route('question');
        $type = QuestionType::tryFrom((string) $this->input('type')) ?? $current?->type;
        $options = $this->input('options');

        if ($type === null || ! $type->hasPairs() || ! is_array($options)) {
            return;
        }

        $seen = [];

        foreach ($options as $i => $option) {
            if (! is_array($option) || ! empty($option['side']) || ! isset($option['match_key'])) {
                continue;
            }

            $key = (string) $option['match_key'];
            $options[$i]['side'] = isset($seen[$key]) ? PairSide::Second->value : PairSide::First->value;
            $seen[$key] = true;
        }

        $this->merge(['options' => $options]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $presence = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];

        return [
            'lesson_outcome_uid' => [...$presence, 'string', 'size:26'],
            'type' => [...$presence, Rule::enum(QuestionType::class)],
            'mark' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'prompt' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'prompt_image_media_id' => ['sometimes', 'nullable', 'integer', $this->media(MediaKind::Image)],
            'prompt_audio_media_id' => ['sometimes', 'nullable', 'integer', $this->media(MediaKind::Audio)],
            'explanation' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'explanation_image_media_id' => ['sometimes', 'nullable', 'integer', $this->media(MediaKind::Image)],
            'options' => ['sometimes', 'array', 'max:'.QuestionStructure::MAX_OPTIONS],
            'options.*.text' => ['nullable', 'string', 'max:500'],
            'options.*.media_id' => ['nullable', 'integer', $this->media(MediaKind::Image, MediaKind::Audio)],
            'options.*.is_correct' => ['sometimes', 'boolean'],
            'options.*.correct_position' => ['nullable', 'integer', 'min:1', 'max:'.QuestionStructure::MAX_OPTIONS],
            'options.*.match_key' => ['nullable', 'string', 'max:20'],
            'options.*.side' => ['nullable', Rule::enum(PairSide::class)],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var Question|null $current */
            $current = $this->route('question');
            $prompt = $this->has('prompt') ? $this->input('prompt') : $current?->prompt;
            $promptImage = $this->has('prompt_image_media_id') ? $this->input('prompt_image_media_id') : $current?->prompt_image_media_id;

            if (trim((string) $prompt) === '' && empty($promptImage)) {
                $validator->errors()->add('prompt', __('assessment.prompt_content'));

                return;
            }

            $type = QuestionType::tryFrom((string) $this->input('type')) ?? $current?->type;

            if ($type === null || (! $this->has('options') && ! $this->has('type') && ! $this->has('prompt'))) {
                return;
            }

            $options = match (true) {
                $this->has('options') => $this->input('options', []),
                $current !== null => $current->optionsForChecks(),
                default => [],
            };

            foreach (QuestionStructure::errors($type, $options, $prompt) as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        }];
    }

    private function media(MediaKind ...$kinds): Exists
    {
        return Rule::exists('media_assets', 'id')->whereIn('kind', array_map(fn (MediaKind $kind): string => $kind->value, $kinds));
    }
}
