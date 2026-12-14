<?php

namespace App\Http\Requests\Portal\School;

use App\Services\Portal\Roles\RolesCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Assign (POST) or edit (PATCH) a staff member's role on the roles screen.
 * PATCH never changes the role itself.
 */
class StaffRoleRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $assigning = $this->isMethod('post');
        $role = $assigning ? ['required', 'string', Rule::in(array_keys(RolesCatalog::roles()))] : ['prohibited'];

        return [
            'roleKey' => $role,
            'scope' => [$assigning ? 'required' : 'sometimes', 'array'],
            'scope.type' => ['required_with:scope', 'string', Rule::in(['school', 'curriculum', 'stage'])],
            'scope.targetIds' => ['sometimes', 'array'],
            'scope.targetIds.*' => ['string', 'max:32'],
            'permissionKeys' => [$assigning ? 'present' : 'sometimes', 'array'],
            'permissionKeys.*' => ['string', 'distinct'],
        ];
    }

    /**
     * @return array{roleKey?: string, scope?: array{type?: string, targetIds?: list<string>}, permissionKeys?: list<string>}
     */
    public function assignment(): array
    {
        $data = [];

        if ($this->exists('roleKey')) {
            $data['roleKey'] = (string) $this->input('roleKey');
        }

        if ($this->exists('scope')) {
            $data['scope'] = [
                'type' => $this->input('scope.type'),
                'targetIds' => array_map('strval', (array) $this->input('scope.targetIds', [])),
            ];
        }

        if ($this->exists('permissionKeys')) {
            $data['permissionKeys'] = array_values(array_map('strval', (array) $this->input('permissionKeys', [])));
        }

        return $data;
    }
}
