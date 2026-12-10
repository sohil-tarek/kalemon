<?php

namespace App\Http\Requests\Portal;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'gender' => ['sometimes', 'nullable', 'in:m,f'],
            'locale' => ['sometimes', 'required', Rule::in(['ar', 'en'])],
        ];
    }
}
