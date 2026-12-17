<?php

namespace App\Http\Requests\Platform\Content;

use App\Enums\LessonFunction;
use Illuminate\Validation\Rule;

class LessonRequest extends ContentRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'unit_uid' => $this->isCreate() ? ['required', 'string', $this->inVersion('units')] : ['prohibited'],
            'code' => [...$this->presence(), 'string', 'max:30', $this->uniqueInVersion('lessons', 'code', $this->route('lesson'))],
            'title' => [...$this->presence(), 'string', 'max:190'],
            'function' => ['sometimes', 'required', Rule::enum(LessonFunction::class)],
            ...$this->imageRule(),
        ];
    }
}
