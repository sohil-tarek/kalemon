<?php

namespace App\Http\Requests\Portal\School;

use App\Services\Portal\SchoolContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Bulk actions on the selected rows: { student_ids | teacher_ids: [...] } (+ group_id / format).
 */
class BulkStudentsRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        $key = $this->idsKey();

        return [
            $key => ['required', 'array', 'min:1', 'max:500'],
            $key.'.*' => ['integer', 'distinct'],
            'group_id' => [$this->routeIs('*.move-group', '*.assign-group') ? 'required' : 'prohibited', 'integer', Rule::exists('learner_groups', 'id')->where('institution_id', $schoolId)->whereNull('archived_at')],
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
        return array_values(array_map('intval', $this->validated($this->idsKey())));
    }

    /**
     * student_ids on the students page, teacher_ids on the teachers page.
     */
    private function idsKey(): string
    {
        return $this->routeIs('*.teachers.*') ? 'teacher_ids' : 'student_ids';
    }
}
