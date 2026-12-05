<?php

namespace App\Http\Requests\Platform\Operations;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "نفّذ" (note optional) or "رفض بملاحظة" (note required).
 */
class ResolveSchoolRequestRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'resolution_note' => [$this->routeIs('*.reject') ? 'required' : 'nullable', 'string', 'max:2000'],
        ];
    }
}
