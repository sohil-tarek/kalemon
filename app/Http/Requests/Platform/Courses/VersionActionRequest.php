<?php

namespace App\Http\Requests\Platform\Courses;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Starting a draft or publishing a version: an optional summary ("تعديل 3 وحدات").
 */
class VersionActionRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'change_summary' => ['nullable', 'string', 'max:500'],
        ];
    }
}
