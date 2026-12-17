<?php

namespace App\Http\Requests\Platform\Content;

use App\Models\Course;
use App\Models\CourseVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Shared helpers for content-tree requests. POST = create (parent required), PATCH = partial update.
 */
abstract class ContentRequest extends FormRequest
{
    protected function isCreate(): bool
    {
        return $this->isMethod('post');
    }

    /**
     * `required` on create, `sometimes|required` on update.
     *
     * @return list<string>
     */
    protected function presence(): array
    {
        return $this->isCreate() ? ['required'] : ['sometimes', 'required'];
    }

    /**
     * Optional cover uploaded with the create or update request.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function imageRule(): array
    {
        return [
            'image' => ['sometimes', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:'.(int) config('kalemon.media.max_kb.image')],
        ];
    }

    protected function version(): CourseVersion
    {
        return $this->route('version');
    }

    protected function course(): Course
    {
        return $this->route('course');
    }

    /**
     * A uid that exists in this version's table.
     */
    protected function inVersion(string $table): Exists
    {
        return Rule::exists($table, 'uid')->where('course_version_id', $this->version()->id);
    }

    /**
     * A column value that is unique inside this version (ignoring the row being edited).
     */
    protected function uniqueInVersion(string $table, string $column, ?Model $current): Unique
    {
        $rule = Rule::unique($table, $column)->where('course_version_id', $this->version()->id);

        return $current === null ? $rule : $rule->ignore($current->id);
    }
}
