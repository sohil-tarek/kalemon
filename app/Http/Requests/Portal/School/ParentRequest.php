<?php

namespace App\Http\Requests\Portal\School;

use App\Models\InstitutionGuardian;
use App\Services\Portal\SchoolContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add (POST, linked to one student) or change (PATCH) a guardian of the school.
 */
class ParentRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $schoolId = app(SchoolContext::class)->schoolId();
        $row = $this->route('parent') === null ? null : InstitutionGuardian::query()->where('institution_id', $schoolId)->find($this->route('parent'));

        return [
            'full_name' => [...$presence, 'string', 'max:150'],
            'gender' => ['sometimes', 'nullable', 'in:m,f'],
            'email' => [...$presence, 'string', 'email', 'max:190', Rule::unique('users', 'email')->ignore($row?->guardian_id)],
            'password' => $creating ? ['required', 'string', 'min:8', 'max:100'] : ['sometimes', 'nullable', 'string', 'min:8', 'max:100'],
            'student_id' => $creating
                ? ['required', 'integer', Rule::exists('learners', 'id')->where('institution_id', $schoolId)]
                : ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('school.parent_attributes');
    }

    /**
     * @return array<string, mixed>
     */
    public function parentData(): array
    {
        $data = $this->safe()->only(['full_name', 'gender', 'email', 'password', 'student_id']);

        foreach (['full_name', 'email'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = trim($data[$key]);
            }
        }

        return $data;
    }
}
