<?php

namespace App\Http\Requests\Platform\Content;

use App\Enums\ActiveStatus;
use App\Enums\ElementPhase;
use App\Models\ContentType;
use App\Services\Content\ElementDataRules;
use Illuminate\Validation\Rule;

class LessonElementRequest extends ContentRequest
{
    /**
     * `data` is checked against the content type's fields. Whether the outcome and the
     * vocabulary belong to this lesson is checked in the controller.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $allowedTypes = Rule::exists('content_type_course', 'content_type_id')->where('course_id', $this->course()->id);

        return [
            'lesson_uid' => $this->isCreate() ? ['required', 'string', $this->inVersion('lessons')] : ['prohibited'],
            'content_type_id' => $this->isCreate()
                ? ['required', 'integer', Rule::exists('content_types', 'id')->where('status', ActiveStatus::Active->value), $allowedTypes]
                : ['prohibited'],
            'lesson_outcome_uid' => ['sometimes', 'nullable', 'string', $this->inVersion('lesson_outcomes')],
            'title' => [...$this->presence(), 'string', 'max:190'],
            'phase' => [...$this->presence(), Rule::enum(ElementPhase::class)],
            'vocabulary_item_uids' => ['sometimes', 'array'],
            'vocabulary_item_uids.*' => ['string', 'distinct', $this->inVersion('vocabulary_items')],
            'exam_id' => ['sometimes', 'nullable', 'integer', Rule::exists('exams', 'id')->where('course_id', $this->course()->id)],
            ...$this->dataRules(),
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function dataRules(): array
    {
        $type = $this->isCreate()
            ? ContentType::query()->with('fields')->find($this->integer('content_type_id'))
            : $this->route('element')->contentType()->with('fields')->first();

        return $type === null ? ['data' => ['nullable', 'array']] : ElementDataRules::for($type);
    }
}
