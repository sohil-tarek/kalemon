<?php

namespace App\Http\Requests\Platform\Media;

use Illuminate\Foundation\Http\FormRequest;

class LinkVideoRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'url' => ['required', 'url:https', 'max:500'],
            'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:86400'],
        ];
    }
}
