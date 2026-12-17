<?php

namespace App\Http\Requests\Platform\ContentTypes;

use App\Enums\FieldDataKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Create (POST) or change (PATCH) a content type. Also used by the proposal approval,
 * which sends the same definition (name optional there: the proposal's name is the default).
 */
class ContentTypeRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post') && ! $this->routeIs('*.approve');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $current = $this->route('contentType');

        return [
            'name' => [...$presence, 'string', 'max:100'],
            'symbol' => [
                ...($this->routeIs('*.approve') ? ['required'] : $presence),
                'string', 'min:1', 'max:2',
                Rule::unique('content_types', 'symbol')->ignore($current?->id),
            ],
            'fields' => ['sometimes', 'array', 'max:20'],
            'fields.*.field_key' => ['required', 'string', 'max:50', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct'],
            'fields.*.name' => ['required', 'string', 'max:100'],
            'fields.*.data_kind' => ['required', Rule::enum(FieldDataKind::class)],
            'fields.*.is_required' => ['sometimes', 'boolean'],
            'course_ids' => ['sometimes', 'array'],
            'course_ids.*' => ['integer', 'distinct', Rule::exists('courses', 'id')],
            'review_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'image' => ['sometimes', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:'.(int) config('kalemon.media.max_kb.image')],
        ];
    }

    public function cover(): ?UploadedFile
    {
        $file = $this->file('image');

        return $file instanceof UploadedFile ? $file : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $data = $this->safe()->only(['name', 'symbol', 'fields', 'course_ids', 'review_note']);

        if (isset($data['course_ids'])) {
            $data['course_ids'] = array_map('intval', $data['course_ids']);
        }

        return $data;
    }
}
