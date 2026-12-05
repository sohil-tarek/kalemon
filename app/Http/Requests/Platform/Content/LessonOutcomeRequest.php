<?php

namespace App\Http\Requests\Platform\Content;

class LessonOutcomeRequest extends ContentRequest
{
    /**
     * Whether the unit outcome belongs to the lesson's unit is checked in the controller.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'lesson_uid' => $this->isCreate() ? ['required', 'string', $this->inVersion('lessons')] : ['prohibited'],
            'unit_outcome_uid' => [...$this->presence(), 'string', $this->inVersion('unit_outcomes')],
            'text' => [...$this->presence(), 'string', 'max:2000'],
        ];
    }
}
