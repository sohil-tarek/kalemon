<?php

namespace App\Http\Requests\Platform\Learners;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLearnerRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $thisYear = (int) now()->format('Y');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'birth_year' => ['sometimes', 'nullable', 'integer', 'min:'.($thisYear - 100), 'max:'.$thisYear],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
        ];
    }
}
