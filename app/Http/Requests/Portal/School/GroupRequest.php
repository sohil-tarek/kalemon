<?php

namespace App\Http\Requests\Portal\School;

use App\Enums\ContentStatus;
use App\Enums\GroupDuration;
use App\Enums\InstitutionRole;
use App\Enums\TeachingMode;
use App\Enums\UserStatus;
use App\Models\Course;
use App\Models\Division;
use App\Models\LearnerGroup;
use App\Services\Portal\SchoolContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            'grade_levels' => ['sometimes', 'array', 'max:12'],
            'grade_levels.*' => ['integer', 'distinct', 'between:1,12'],
            'division_uids' => ['sometimes', 'array', 'max:50'],
            'division_uids.*' => ['string', 'distinct', 'size:26'],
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

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->exists('division_uids') || $validator->errors()->isNotEmpty()) {
                return;
            }

            $courseId = $this->input('course_id');
            if ($courseId === null && $this->route('group') !== null) {
                $courseId = LearnerGroup::query()->whereKey((int) $this->route('group'))->value('course_id');
            }

            $course = $courseId === null ? null : Course::query()->find((int) $courseId);
            $uids = array_values(array_unique($this->input('division_uids', [])));
            if ($uids === []) {
                return;
            }

            $allowed = $course?->published_version_id === null
                ? []
                : Division::query()
                    ->where('course_version_id', $course->published_version_id)
                    ->where('status', '!=', ContentStatus::Archived)
                    ->whereIn('uid', $uids)
                    ->pluck('uid')
                    ->all();

            if (count($allowed) !== count($uids)) {
                $validator->errors()->add('division_uids', __('school.group_division_invalid'));
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function groupData(): array
    {
        $data = $this->safe()->only(['course_id', 'name', 'grade_level', 'grade_levels', 'division_uids', 'lead_teacher_id', 'assistant_teacher_id', 'student_ids', 'expires_at']);

        if ($this->exists('grade_levels')) {
            $data['grade_levels'] = array_map('intval', $data['grade_levels'] ?? []);
        } elseif ($this->exists('grade_level')) {
            $data['grade_levels'] = $data['grade_level'] === null ? [] : [(int) $data['grade_level']];
        }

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
