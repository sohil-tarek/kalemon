<?php

namespace App\Http\Requests\Portal\School;

use App\Services\Portal\SchoolContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Bulk actions on selected students: { student_ids: [...] } (+ group_id / format).
 */
class BulkStudentsRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        return [
            'student_ids' => ['required', 'array', 'min:1', 'max:500'],
            'student_ids.*' => ['integer', 'distinct'],
            'group_id' => [$this->routeIs('*.move-group') ? 'required' : 'prohibited', 'integer', Rule::exists('learner_groups', 'id')->where('institution_id', $schoolId)],
            'format' => ['sometimes', Rule::in(['csv', 'xlsx'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('school.attributes');
    }

    /**
     * @return list<int>
     */
    public function ids(): array
    {
        return array_values(array_map('intval', $this->validated('student_ids')));
    }
}
