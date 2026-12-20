<?php

namespace App\Http\Requests\Platform\Courses;

use App\Enums\ActiveStatus;
use App\Enums\CourseCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCourseRequest extends FormRequest
{
    /**
     * Course codes are stored in upper case, so compare them that way too.
     */
    protected function prepareForValidation(): void
    {
        if ($this->filled('code')) {
            $this->merge(['code' => strtoupper(trim((string) $this->input('code')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'code' => ['sometimes', 'required', 'string', 'regex:/^[A-Za-z0-9]{2,5}$/', Rule::unique('courses', 'code')->ignore($this->route('course'))],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'category' => ['sometimes', 'required', Rule::enum(CourseCategory::class)],
            'content_language' => ['sometimes', 'required', 'string', 'max:64'],
            'is_pinned' => ['sometimes', 'boolean'],
            'content_type_ids' => ['sometimes', 'array'],
            'content_type_ids.*' => ['integer', 'distinct', Rule::exists('content_types', 'id')->where('status', ActiveStatus::Active->value)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function changes(): array
    {
        return $this->safe()->except(['content_type_ids']);
    }

    /**
     * @return list<int>|null
     */
    public function contentTypeIds(): ?array
    {
        return $this->has('content_type_ids') ? array_map('intval', $this->input('content_type_ids', [])) : null;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.regex' => __('courses.course_code_format'),
        ];
    }
}
