<?php

namespace App\Http\Requests\Platform\Badges;

use App\Enums\BadgeStatus;
use App\Enums\BadgeType;
use App\Enums\BadgeVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST) or change (PATCH, partial) a badge.
 */
class BadgeRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];

        return [
            'name_ar' => [
                ...$presence, 'string', 'min:1', 'max:60',
                Rule::unique('badges', 'name_ar')->ignore($this->route('badge')?->id)->withoutTrashed(),
            ],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:60'],
            'message_ar' => [...$presence, 'string', 'min:1', 'max:160'],
            'message_en' => ['sometimes', 'nullable', 'string', 'max:160'],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:http,https'],
            'type' => [...$presence, Rule::enum(BadgeType::class)],
            'visibility' => [...$presence, 'array', 'min:1'],
            'visibility.*' => ['string', 'distinct', Rule::enum(BadgeVisibility::class)],
            'status' => $creating
                ? ['sometimes', Rule::in([BadgeStatus::Draft->value, BadgeStatus::Active->value])]
                : ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name_ar.unique' => __('badges.name_taken'),
            'visibility.min' => __('badges.visibility_required'),
            'visibility.required' => __('badges.visibility_required'),
            'status.prohibited' => __('badges.status_endpoint'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('badges.attributes');
    }

    /**
     * @return array<string, mixed>
     */
    public function badgeData(): array
    {
        $data = $this->safe()->only(['name_ar', 'name_en', 'message_ar', 'message_en', 'image_url', 'type', 'visibility', 'status']);

        if (isset($data['visibility'])) {
            $data['visibility'] = array_values(array_unique($data['visibility']));
        }

        foreach (['name_ar', 'name_en', 'message_ar', 'message_en'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = trim($data[$key]);
            }
        }

        return $data;
    }
}
