<?php

namespace App\Http\Requests\Portal\School;

use App\Enums\UserType;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\User;
use App\Services\Portal\GuardianLinker;
use App\Services\Portal\SchoolContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Add (POST) or change (PATCH) a student of the school.
 */
class StudentRequest extends FormRequest
{
    public const PHONE = '/^\+?[0-9][0-9\s\-]{6,19}$/';

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $student = $this->student();

        return [
            'full_name' => [...$presence, 'string', 'max:150'],
            'gender' => ['sometimes', 'nullable', 'in:m,f'],
            'email' => [...$presence, 'string', 'email', 'max:190', Rule::unique('users', 'email')->ignore($student?->user_id)],
            'password' => $creating ? ['required', 'string', 'min:8', 'max:100'] : ['sometimes', 'nullable', 'string', 'min:8', 'max:100'],
            'age' => [...$presence, 'integer', 'between:6,20'],
            'group_ids' => ['sometimes', 'array', 'max:20'],
            'group_ids.*' => ['integer', 'distinct', Rule::exists('learner_groups', 'id')->where('institution_id', $this->schoolId())->whereNull('archived_at')],
            'parent_contact' => ['sometimes', 'nullable', 'string', 'max:190', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || $value === '') {
                    return;
                }

                if (! GuardianLinker::isEmail(trim($value)) && preg_match(self::PHONE, trim($value)) !== 1) {
                    $fail(__('school.parent_contact_format'));
                }
            }],
            'send_credentials_to_parent' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $groupIds = $this->input('group_ids', []);
            if (is_array($groupIds) && $groupIds !== []) {
                $courses = LearnerGroup::query()->whereIn('id', $groupIds)->pluck('course_id');
                if ($courses->count() !== $courses->unique()->count()) {
                    $validator->errors()->add('group_ids', __('school.one_group_per_course'));
                }
            }

            $contact = trim((string) $this->input('parent_contact', ''));
            if ($contact !== '' && GuardianLinker::isEmail($contact)) {
                $owner = User::query()->where('email', strtolower($contact))->first();
                if ($owner !== null && $owner->type !== UserType::Guardian) {
                    $validator->errors()->add('parent_contact', __('school.parent_email_taken'));
                }
                if (strtolower($contact) === strtolower((string) $this->input('email', $this->student()?->user?->email))) {
                    $validator->errors()->add('parent_contact', __('school.parent_email_is_student'));
                }
            }

            if ($this->boolean('send_credentials_to_parent') && ($contact === '' || ! GuardianLinker::isEmail($contact))) {
                $validator->errors()->add('send_credentials_to_parent', __('school.credentials_need_parent_email'));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('school.attributes');
    }

    /**
     * @return array<string, mixed>
     */
    public function studentData(): array
    {
        $data = $this->safe()->only(['full_name', 'gender', 'email', 'password', 'age', 'group_ids', 'parent_contact', 'send_credentials_to_parent']);

        if (isset($data['group_ids'])) {
            $data['group_ids'] = array_map('intval', $data['group_ids']);
        }

        foreach (['full_name', 'email'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = trim($data[$key]);
            }
        }

        return $data;
    }

    private function schoolId(): int
    {
        return app(SchoolContext::class)->schoolId();
    }

    private function student(): ?Learner
    {
        $id = $this->route('student');

        return $id === null ? null : Learner::query()->where('institution_id', $this->schoolId())->with('user')->find($id);
    }
}
