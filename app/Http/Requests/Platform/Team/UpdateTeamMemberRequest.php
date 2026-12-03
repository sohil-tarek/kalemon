<?php

namespace App\Http\Requests\Platform\Team;

use App\Enums\PlatformRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeamMemberRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'platform_role' => ['sometimes', 'required', Rule::enum(PlatformRole::class)],
        ];
    }

    /**
     * @return array{name?: string, platform_role?: PlatformRole}
     */
    public function changes(): array
    {
        $changes = $this->safe()->only(['name']);

        if ($this->has('platform_role')) {
            $changes['platform_role'] = $this->enum('platform_role', PlatformRole::class);
        }

        return $changes;
    }
}
