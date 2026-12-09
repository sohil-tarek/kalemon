<?php

namespace App\Http\Requests\Portal;

use App\Enums\PortalRole;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Validation\Rule;

/**
 * School portal login: email, password and the role the user logs in as.
 */
class PortalLoginRequest extends LoginRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'role' => ['required', Rule::enum(PortalRole::class)]];
    }

    public function role(): PortalRole
    {
        return PortalRole::from($this->validated('role'));
    }
}
