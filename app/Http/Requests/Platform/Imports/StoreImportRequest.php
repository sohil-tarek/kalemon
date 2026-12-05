<?php

namespace App\Http\Requests\Platform\Imports;

use App\Enums\ImportGoal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Step 1 of the import wizard: the goal, the course (for an update) and the .xlsx file.
 */
class StoreImportRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'goal' => ['required', Rule::enum(ImportGoal::class)],
            'course_id' => ['nullable', 'required_if:goal,'.ImportGoal::UpdateCourse->value, 'prohibited_if:goal,'.ImportGoal::CreateCourse->value, 'integer', Rule::exists('courses', 'id')],
            'file' => ['required', 'file', 'extensions:xlsx', 'max:'.config('kalemon.media.max_kb.xlsx')],
        ];
    }
}
