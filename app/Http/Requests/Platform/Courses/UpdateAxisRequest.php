<?php

namespace App\Http\Requests\Platform\Courses;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAxisRequest extends FormRequest
{
    /**
     * The code is not editable: outcome codes such as B-L1-01.L depend on it.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ];
    }
}
