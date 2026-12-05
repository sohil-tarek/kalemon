<?php

namespace App\Http\Requests\Platform\Assessment;

use App\Enums\MediaKind;
use App\Enums\QuestionType;
use App\Models\Question;
use App\Services\Assessment\QuestionStructure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) or edit (PATCH) a bank question. The options must fit the question type.
 */
class QuestionRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $presence = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];

        return [
            'lesson_outcome_uid' => [...$presence, 'string', 'size:26'],
            'type' => [...$presence, Rule::enum(QuestionType::class)],
            'prompt' => [...$presence, 'string', 'max:2000'],
            'prompt_audio_media_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media_assets', 'id')->where('kind', MediaKind::Audio->value)],
            'options' => ['sometimes', 'array', 'max:10'],
            'options.*.text' => ['nullable', 'string', 'max:500'],
            'options.*.media_id' => ['nullable', 'integer', Rule::exists('media_assets', 'id')],
            'options.*.is_correct' => ['sometimes', 'boolean'],
            'options.*.correct_position' => ['nullable', 'integer', 'min:1', 'max:10'],
            'options.*.match_key' => ['nullable', 'string', 'max:20'],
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
            $type = QuestionType::tryFrom((string) $this->input('type')) ?? $current?->type;

            if ($type === null || (! $this->has('options') && ! $this->has('type'))) {
                return;
            }

            $options = match (true) {
                $this->has('options') => $this->input('options', []),
                $current !== null => $current->options()->get()->map->only(['text', 'media_id', 'is_correct', 'correct_position', 'match_key'])->all(),
                default => [],
            };

            foreach (QuestionStructure::errors($type, $options) as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        }];
    }
}
