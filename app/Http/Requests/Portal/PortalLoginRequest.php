<?php

namespace App\Http\Requests\Portal;

use App\Enums\PortalRole;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Validation\Rule;

/**
 * School portal login: email and password; `role` is optional (taken from the account).
 */
class PortalLoginRequest extends LoginRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'role' => ['sometimes', 'nullable', Rule::enum(PortalRole::class)]];
    }

    /**
     * The role sent, or null to take it from the account.
     */
    public function role(): ?PortalRole
    {
        return PortalRole::tryFrom((string) $this->validated('role'));
    }
}
