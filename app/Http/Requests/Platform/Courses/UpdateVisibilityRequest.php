<?php

namespace App\Http\Requests\Platform\Courses;

use Illuminate\Foundation\Http\FormRequest;

class UpdateVisibilityRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'visible_to_all_schools' => ['sometimes', 'boolean'],
            'divisions' => ['sometimes', 'array'],
            'divisions.*.uid' => ['required', 'string', 'size:26', 'distinct'],
            'divisions.*.is_visible_to_students' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, bool>
     */
    public function divisionVisibility(): array
    {
        return collect($this->input('divisions', []))
            ->mapWithKeys(fn (array $division): array => [$division['uid'] => (bool) $division['is_visible_to_students']])
            ->all();
    }
}
