<?php

namespace App\Http\Requests\Platform\Content;

use App\Enums\ActiveStatus;
use Illuminate\Validation\Rule;

class UnitOutcomeRequest extends ContentRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'unit_uid' => $this->isCreate() ? ['required', 'string', $this->inVersion('units')] : ['prohibited'],
            'axis_id' => [...$this->presence(), 'integer', Rule::exists('axes', 'id')->where('course_id', $this->course()->id)->where('status', ActiveStatus::Active->value)],
            'text' => [...$this->presence(), 'string', 'max:2000'],
        ];
    }
}
