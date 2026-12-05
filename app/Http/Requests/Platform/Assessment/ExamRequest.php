<?php

namespace App\Http\Requests\Platform\Assessment;

use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST) or edit (PATCH) an exam. Send the uid that matches the scope
 * (lesson_uid / unit_uid / division_uid); quotas for auto mode, question_ids for manual mode.
 */
class ExamRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $presence = $this->isMethod('post') ? ['required'] : ['sometimes', 'required'];

        return [
            'title' => [...$presence, 'string', 'max:190'],
            'scope' => [...$presence, Rule::enum(ExamScope::class)],
            'lesson_uid' => ['nullable', 'string', 'size:26'],
            'unit_uid' => ['nullable', 'string', 'size:26'],
            'division_uid' => ['nullable', 'string', 'size:26'],
            'selection_method' => [...$presence, Rule::enum(ExamSelection::class)],
            'pass_threshold' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'max_attempts' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'time_limit_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:600'],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'counts_toward_mastery' => ['sometimes', 'boolean'],
            'quotas' => ['sometimes', 'array', 'max:20'],
            'quotas.*.unit_outcome_uid' => ['required', 'string', 'size:26', 'distinct'],
            'quotas.*.question_count' => ['required', 'integer', 'min:1', 'max:50'],
            'question_ids' => ['sometimes', 'array', 'max:100'],
            'question_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function examData(): array
    {
        $data = $this->validated();

        if (isset($data['question_ids'])) {
            $data['question_ids'] = array_map('intval', $data['question_ids']);
        }

        return $data;
    }
}
