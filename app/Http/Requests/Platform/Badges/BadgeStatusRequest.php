<?php

namespace App\Http\Requests\Platform\Badges;

use App\Enums\BadgeStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /badges/{badge}/status: { "status": "draft" | "active" | "disabled" }.
 */
class BadgeStatusRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::enum(BadgeStatus::class)]];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('badges.attributes');
    }

    public function status(): BadgeStatus
    {
        return BadgeStatus::from($this->validated('status'));
    }
}
