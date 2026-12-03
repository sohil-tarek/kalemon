<?php

namespace App\Http\Requests\Platform\Institutions;

use Illuminate\Foundation\Http\FormRequest;

class SuspendInstitutionRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
