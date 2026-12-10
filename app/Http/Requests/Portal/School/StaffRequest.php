<?php

namespace App\Http\Requests\Portal\School;

use App\Enums\InstitutionRole;
use App\Enums\StaffScopeType;
use App\Models\InstitutionMember;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\StaffScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Add (POST) or change (PATCH) a staff member. Permissions are never accepted here: they come
 * from the roles page (`delegated_permissions` / `has_all_permissions` are refused).
 */
class StaffRequest extends FormRequest
{
    /** @var array{0: StaffScopeType, 1: list<int|string>}|null */
    private ?array $scope = null;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $schoolId = app(SchoolContext::class)->schoolId();
        $member = $this->route('staff') === null ? null : InstitutionMember::query()->where('institution_id', $schoolId)->find($this->route('staff'));

        return [
            'full_name' => [...$presence, 'string', 'max:150'],
            'gender' => ['sometimes', 'nullable', 'in:m,f'],
            'email' => [...$presence, 'string', 'email', 'max:190', Rule::unique('users', 'email')->ignore($member?->user_id)],
            'password' => $creating ? ['required', 'string', 'min:8', 'max:100'] : ['sometimes', 'nullable', 'string', 'min:8', 'max:100'],
            'role' => [...$presence, 'string', Rule::in(array_map(fn (InstitutionRole $r): string => $r->staffValue(), InstitutionRole::staff()))],
            'scope' => ['sometimes', 'array'],
            'scope.type' => ['required_with:scope', 'string'],
            'scope.values' => ['sometimes', 'array', 'max:50'],
            'delegated_permissions' => ['prohibited'],
            'has_all_permissions' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'delegated_permissions.prohibited' => __('school.permissions_from_roles_page'),
            'has_all_permissions.prohibited' => __('school.permissions_from_roles_page'),
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->has('scope') || $validator->errors()->has('scope.type')) {
                return;
            }

            $result = StaffScope::normalise((array) $this->input('scope'), app(SchoolContext::class)->school());

            if (is_string($result)) {
                $validator->errors()->add('scope', __('school.scope.invalid_'.$result));
            } else {
                $this->scope = $result;
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('school.staff_attributes');
    }

    /**
     * @return array<string, mixed>
     */
    public function staffData(): array
    {
        $data = $this->safe()->only(['full_name', 'gender', 'email', 'password']);

        foreach (['full_name', 'email'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = trim($data[$key]);
            }
        }

        if ($this->filled('role')) {
            $data['role'] = InstitutionRole::fromStaffValue($this->validated('role'));
        }

        if ($this->scope !== null) {
            [$data['scope_type'], $data['scope_values']] = $this->scope;
        }

        return $data;
    }

    /**
     * @return array{0: StaffScopeType, 1: list<int|string>}|null
     */
    public function scope(): ?array
    {
        return $this->scope;
    }
}
