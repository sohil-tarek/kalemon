<?php

namespace App\Http\Requests\Platform\Courses;

use App\Enums\ActiveStatus;
use App\Enums\CourseCategory;
use App\Enums\DivisionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The "New course" wizard. POST /courses validates all 4 steps;
 * POST /courses/validate?step=N validates one step without saving.
 */
class StoreCourseRequest extends FormRequest
{
    public const STEPS = 4;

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
        $steps = [
            1 => [
                'name' => ['required', 'string', 'max:150'],
                'code' => ['required', 'string', 'regex:/^[A-Za-z0-9]{2,5}$/', Rule::unique('courses', 'code')],
                'description' => ['nullable', 'string', 'max:2000'],
                'category' => ['required', Rule::enum(CourseCategory::class)],
                'content_language' => ['required', 'string', 'max:64'],
                'brand_id' => ['nullable', 'integer', Rule::exists('brands', 'id')],
            ],
            2 => [
                'division_type' => ['required', Rule::enum(DivisionType::class)],
                'division_count' => ['nullable', 'required_without:divisions', 'integer', 'min:1', 'max:30'],
                'divisions' => ['nullable', 'array', 'min:1', 'max:30'],
                'divisions.*.code' => ['required', 'string', 'max:20', 'distinct'],
                'divisions.*.name' => ['required', 'string', 'max:150'],
            ],
            3 => [
                'axes' => ['nullable', 'array', 'min:1', 'max:12'],
                'axes.*.code' => ['required', 'string', 'regex:/^[A-Za-z]$/', 'distinct:ignore_case'],
                'axes.*.name' => ['required', 'string', 'max:100'],
                'axes.*.color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            ],
            4 => [
                'content_type_ids' => ['nullable', 'array'],
                'content_type_ids.*' => ['integer', 'distinct', Rule::exists('content_types', 'id')->where('status', ActiveStatus::Active->value)],
            ],
        ];

        $step = $this->step();

        return $step !== null ? $steps[$step] : array_merge(...array_values($steps));
    }

    public function step(): ?int
    {
        if (! $this->routeIs('*.courses.validate')) {
            return null;
        }

        $step = (int) $this->query('step', 0);

        return $step >= 1 && $step <= self::STEPS ? $step : 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function wizardData(): array
    {
        return [
            ...$this->safe()->except(['division_type']),
            'division_type' => $this->enum('division_type', DivisionType::class),
            // Not sent → null → every active content type is switched on (CreateCourse).
            'content_type_ids' => $this->input('content_type_ids') === null ? null : array_map('intval', $this->input('content_type_ids')),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.regex' => __('courses.course_code_format'),
            'axes.*.code.regex' => __('courses.axis_code_format'),
        ];
    }
}
