<?php

namespace App\Http\Requests\Platform\Learners;

use App\Enums\CourseStatus;
use App\Enums\UserType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "New independent learner": an adult with their own email, or a child with a guardian email.
 */
class StoreLearnerRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['email', 'guardian_email'] as $field) {
            if ($this->filled($field)) {
                $this->merge([$field => mb_strtolower(trim((string) $this->input($field)))]);
            }
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $thisYear = (int) now()->format('Y');

        return [
            'name' => ['required', 'string', 'max:150'],
            'is_adult' => ['required', 'boolean'],
            'birth_year' => ['nullable', 'required_if_declined:is_adult', 'integer', 'min:'.($thisYear - 100), 'max:'.$thisYear],
            'country_code' => ['nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
            'email' => ['nullable', 'required_if_accepted:is_adult', 'prohibited_if_declined:is_adult', 'email', 'max:190', Rule::unique('users', 'email')],
            'guardian_email' => [
                'nullable', 'required_if_declined:is_adult', 'prohibited_if_accepted:is_adult', 'email', 'max:190',
                // A guardian may already exist (siblings), but the email must not belong to another kind of account.
                Rule::unique('users', 'email')->where(fn ($query) => $query->where('type', '!=', UserType::Guardian->value)),
            ],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'course_ids' => ['required', 'array', 'min:1'],
            'course_ids.*' => ['integer', 'distinct', Rule::exists('courses', 'id')->whereNotNull('published_version_id')->whereNot('status', CourseStatus::UnderConstruction->value)],
        ];
    }

    /**
     * @return array{name: string, is_adult: bool, birth_year: int|null, country_code: string|null,
     *     email: string|null, guardian_email: string|null, guardian_name: string|null, course_ids: list<int>}
     */
    public function learnerData(): array
    {
        return [
            'name' => $this->string('name')->value(),
            'is_adult' => $this->boolean('is_adult'),
            'birth_year' => $this->filled('birth_year') ? $this->integer('birth_year') : null,
            'country_code' => $this->input('country_code'),
            'email' => $this->input('email'),
            'guardian_email' => $this->input('guardian_email'),
            'guardian_name' => $this->input('guardian_name'),
            'course_ids' => array_map('intval', $this->input('course_ids', [])),
        ];
    }
}
