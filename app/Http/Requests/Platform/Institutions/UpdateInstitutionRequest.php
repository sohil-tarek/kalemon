<?php

namespace App\Http\Requests\Platform\Institutions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInstitutionRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:190'],
            'country_code' => ['sometimes', 'required', 'string', 'size:2', Rule::exists('countries', 'code')],
            'timezone' => ['sometimes', 'required', 'string', 'timezone:all'],
            'student_seats' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000'],
            'teacher_seats' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
            'staff_seats' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000'],
            'contract_start' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'contract_end' => ['sometimes', 'required', 'date_format:Y-m-d', Rule::when(
                $this->has('contract_start'),
                ['after_or_equal:contract_start'],
                ['after_or_equal:'.($this->route('institution')?->contract_start?->toDateString() ?? '1970-01-01')],
            )],
            'trial_ends_at' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}
