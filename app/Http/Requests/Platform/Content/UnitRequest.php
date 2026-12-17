<?php

namespace App\Http\Requests\Platform\Content;

use App\Enums\ActiveStatus;
use Illuminate\Validation\Rule;

class UnitRequest extends ContentRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'division_uid' => $this->isCreate() ? ['required', 'string', $this->inVersion('divisions')] : ['prohibited'],
            'code' => [...$this->presence(), 'string', 'max:20', $this->uniqueInVersion('units', 'code', $this->route('unit'))],
            'title' => [...$this->presence(), 'string', 'max:190'],
            'dominant_axis_id' => ['sometimes', 'nullable', 'integer', Rule::exists('axes', 'id')->where('course_id', $this->course()->id)->where('status', ActiveStatus::Active->value)],
            ...$this->imageRule(),
        ];
    }
}
