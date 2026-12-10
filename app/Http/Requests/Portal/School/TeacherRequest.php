<?php

namespace App\Http\Requests\Portal\School;

use App\Models\InstitutionMember;
use App\Services\Portal\SchoolContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add (POST) or change (PATCH) a teacher of the school.
 */
class TeacherRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $schoolId = app(SchoolContext::class)->schoolId();
        $teacher = $this->route('teacher') === null ? null : InstitutionMember::query()->where('institution_id', $schoolId)->find($this->route('teacher'));

        return [
            'full_name' => [...$presence, 'string', 'max:150'],
            'gender' => ['sometimes', 'nullable', 'in:m,f'],
            'email' => [...$presence, 'string', 'email', 'max:190', Rule::unique('users', 'email')->ignore($teacher?->user_id)],
            'password' => $creating ? ['required', 'string', 'min:8', 'max:100'] : ['sometimes', 'nullable', 'string', 'min:8', 'max:100'],
            'course_ids' => ['sometimes', 'array', 'max:20'],
            'course_ids.*' => ['integer', 'distinct', Rule::exists('institution_course', 'course_id')->where('institution_id', $schoolId)->where('is_enabled', true)],
            'is_supervisor' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('school.teacher_attributes');
    }

    /**
     * @return array<string, mixed>
     */
    public function teacherData(): array
    {
        $data = $this->safe()->only(['full_name', 'gender', 'email', 'password', 'course_ids', 'is_supervisor']);

        if (isset($data['course_ids'])) {
            $data['course_ids'] = array_map('intval', $data['course_ids']);
        }

        foreach (['full_name', 'email'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = trim($data[$key]);
            }
        }

        return $data;
    }
}
