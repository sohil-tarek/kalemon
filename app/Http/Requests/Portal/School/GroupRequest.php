<?php

namespace App\Http\Requests\Portal\School;

use App\Enums\GroupDuration;
use App\Enums\InstitutionRole;
use App\Enums\TeachingMode;
use App\Enums\UserStatus;
use App\Services\Portal\SchoolContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST) or change (PATCH) a class group. The lead teacher is required when creating and
 * may be set to null later (the group then needs a teacher).
 */
class GroupRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $schoolId = app(SchoolContext::class)->schoolId();
        $teacher = Rule::exists('institution_members', 'id')
            ->where('institution_id', $schoolId)
            ->where('role', InstitutionRole::Teacher->value)
            ->whereNot('status', UserStatus::Suspended->value);

        return [
            'course_id' => [...$presence, 'integer', Rule::exists('institution_course', 'course_id')->where('institution_id', $schoolId)->where('is_enabled', true)],
            'name' => [...$presence, 'string', 'max:150', Rule::unique('learner_groups', 'name')->where('institution_id', $schoolId)->whereNull('archived_at')->ignore($this->route('group'))],
            'learning_mode' => [...$presence, Rule::in(['class', 'self', 'hybrid'])],
            'grade_level' => ['sometimes', 'nullable', 'integer', 'between:1,12'],
            'lead_teacher_id' => $creating ? ['required', 'integer', $teacher] : ['sometimes', 'nullable', 'integer', $teacher],
            'assistant_teacher_id' => ['sometimes', 'nullable', 'integer', $teacher, 'different:lead_teacher_id'],
            'student_ids' => ['sometimes', 'array', 'max:500'],
            'student_ids.*' => ['integer', 'distinct', Rule::exists('learners', 'id')->where('institution_id', $schoolId)],
            'duration_type' => ['sometimes', Rule::enum(GroupDuration::class)],
            'expires_at' => ['nullable', 'required_if:duration_type,temporary', 'date_format:Y-m-d', 'after:today'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('school.group_attributes');
    }

    /**
     * @return array<string, mixed>
     */
    public function groupData(): array
    {
        $data = $this->safe()->only(['course_id', 'name', 'grade_level', 'lead_teacher_id', 'assistant_teacher_id', 'student_ids', 'expires_at']);

        if ($this->has('learning_mode')) {
            $data['teaching_mode'] = TeachingMode::fromPortal($this->validated('learning_mode'));
        }

        if ($this->has('duration_type')) {
            $data['duration_type'] = GroupDuration::from($this->validated('duration_type'));
        }

        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        return $data;
    }
}
