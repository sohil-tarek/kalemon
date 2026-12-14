<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\AssignStaffRole;
use App\Enums\InstitutionRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\StaffRoleRequest;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Services\Portal\Roles\RolesCatalog;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\StaffScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * School portal · roles and delegation (/school/roles).
 * Reads are for anyone who can see staff. Writes need `roles.assign` (the director).
 */
class StaffRoleController extends Controller
{
    public function overview(): JsonResponse
    {
        return $this->payload($this->summary($this->school()));
    }

    public function staff(Request $request): JsonResponse
    {
        $school = $this->school();
        $query = $this->roster($school);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->whereHas('user', function (Builder $user) use ($search): void {
                $user->where(function (Builder $inner) use ($search): void {
                    $inner->whereLike('name', '%'.$search.'%')->orWhereLike('email', '%'.$search.'%');
                });
            });
        }

        if ($roleKey = (string) $request->query('roleKey', '')) {
            $stored = RolesCatalog::role($roleKey)['stored'] ?? null;
            $query->where('role', $stored ?? '___');
        }

        $hasRole = $request->query('hasRole');
        if ($hasRole === 'true' || $hasRole === '1') {
            $query->where('role', '!=', InstitutionRole::None->value);
        } elseif ($hasRole === 'false' || $hasRole === '0') {
            $query->where('role', InstitutionRole::None->value);
        }

        $pageSize = min(100, max(1, (int) $request->query('pageSize', 25)));
        $page = $query->paginate($pageSize, ['institution_members.*'], 'page', max(1, (int) $request->query('page', 1)));

        return $this->payload(
            collect($page->items())->map(fn (InstitutionMember $member): array => $this->row($member, $school))->all(),
            ['page' => $page->currentPage(), 'pageSize' => $page->perPage(), 'total' => $page->total()],
            ['summary' => $this->summary($school)],
        );
    }

    public function roles(): JsonResponse
    {
        $school = $this->school();
        $holders = $this->roster($school)->get()->groupBy(fn (InstitutionMember $member): string => $member->role->value);

        $roles = [];
        foreach (RolesCatalog::roles() as $key => $role) {
            $people = $holders->get($role['stored'], collect());
            $delegatable = RolesCatalog::delegatable($key);
            $roles[] = [
                'key' => $key,
                'label' => $role['label'],
                'description' => $role['description'],
                'holders' => $people->map(fn (InstitutionMember $member): array => [
                    'staffId' => (string) $member->id,
                    'name' => (string) $member->user?->name,
                ])->values()->all(),
                'delegatablePermissionsCount' => count($delegatable),
                'delegatablePermissions' => $delegatable,
                'assignable' => (bool) $role['assignable'],
                'scopeModel' => RolesCatalog::scopeModel($key),
            ];
        }

        return $this->payload($roles);
    }

    public function matrix(): JsonResponse
    {
        return $this->payload([
            'roles' => RolesCatalog::roleColumns(),
            'groups' => RolesCatalog::matrixGroups(),
            'legend' => config('school_roles.legend'),
        ]);
    }

    public function assignmentOptions(): JsonResponse
    {
        $school = $this->school();
        $roles = [];
        foreach (RolesCatalog::roles() as $key => $role) {
            if (! $role['assignable']) {
                continue;
            }
            $roles[] = [
                'key' => $key,
                'label' => $role['label'],
                'subtitle' => $role['description'],
                'delegatablePermissions' => RolesCatalog::delegatable($key),
                'scopeModel' => RolesCatalog::scopeModel($key),
            ];
        }

        $staff = $this->roster($school)->get()->map(function (InstitutionMember $member): array {
            $key = RolesCatalog::apiKey($member->role);

            return [
                'staffId' => (string) $member->id,
                'name' => (string) $member->user?->name,
                'currentRole' => $key === null || $member->role === InstitutionRole::None ? null : [
                    'key' => $key,
                    'label' => RolesCatalog::role($key)['label'] ?? $member->role->label(),
                ],
            ];
        })->all();

        return $this->payload([
            'roles' => $roles,
            'staff' => $staff,
            'scopeTargets' => [
                'curricula' => $school->courses()->wherePivot('is_enabled', true)->orderBy('courses.name')->get(['courses.id', 'courses.name'])
                    ->map(fn (Course $course): array => ['id' => (string) $course->id, 'name' => $course->name])->all(),
                'stages' => array_map(fn (string $stage): array => ['id' => $stage, 'name' => __('school.stages.'.$stage)], StaffScope::STAGES),
            ],
        ]);
    }

    public function store(StaffRoleRequest $request, string $staff, AssignStaffRole $assign): JsonResponse
    {
        $school = $this->school();
        $member = $assign->assign($school, $this->member($school, $staff), $request->assignment(), $this->context()->member);

        return $this->payload($this->row($member->load('user'), $school), status: 201);
    }

    public function update(StaffRoleRequest $request, string $staff, AssignStaffRole $assign): JsonResponse
    {
        $school = $this->school();
        $member = $assign->update($school, $this->member($school, $staff), $request->assignment(), $this->context()->member);

        return $this->payload($this->row($member->load('user'), $school));
    }

    public function destroy(string $staff, AssignStaffRole $assign): JsonResponse
    {
        $school = $this->school();
        $member = $assign->remove($school, $this->member($school, $staff), $this->context()->member);

        return $this->payload($this->row($member->load('user'), $school));
    }

    /**
     * Staff of this school, including people whose role was removed. Teachers stay on the teachers page.
     *
     * @return Builder<InstitutionMember>
     */
    private function roster(Institution $school): Builder
    {
        return $this->members($school)
            ->with('user:id,name,email')
            ->join('users', 'users.id', '=', 'institution_members.user_id')
            ->orderBy('users.name')
            ->select('institution_members.*');
    }

    /**
     * @return Builder<InstitutionMember>
     */
    private function members(Institution $school): Builder
    {
        $roles = [...array_map(fn (InstitutionRole $role): string => $role->value, InstitutionRole::staff()), InstitutionRole::None->value];

        return InstitutionMember::query()->where('institution_id', $school->id)->whereIn('role', $roles);
    }

    private function member(Institution $school, string $staff): InstitutionMember
    {
        return $this->members($school)->with('user:id,name,email')->whereKey($staff)->firstOrFail();
    }

    /**
     * @return array{staffTotal: int, withRole: int, withoutRole: int}
     */
    private function summary(Institution $school): array
    {
        $total = (int) $this->members($school)->count();
        $without = (int) $this->members($school)->where('role', InstitutionRole::None)->count();

        return ['staffTotal' => $total, 'withRole' => $total - $without, 'withoutRole' => $without];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(InstitutionMember $member, Institution $school): array
    {
        $key = RolesCatalog::apiKey($member->role);
        $locked = $member->role === InstitutionRole::SchoolAdmin || $member->role === InstitutionRole::Teacher;

        return [
            'staffId' => (string) $member->id,
            'name' => (string) $member->user?->name,
            'email' => $member->user?->email,
            'avatarInitial' => mb_substr(trim((string) preg_replace('/^(أ\.|د\.|م\.)\s*/u', '', (string) $member->user?->name)), 0, 1),
            'role' => $key === null || $member->role === InstitutionRole::None ? null : [
                'key' => $key,
                'label' => RolesCatalog::role($key)['label'] ?? $member->role->label(),
            ],
            'scope' => RolesCatalog::presentScope($member, $school),
            'delegatedPermissions' => RolesCatalog::presentPermissions($member->delegated_permissions ?? []),
            'editable' => ! $locked,
            'notEditableReason' => $locked ? 'يُدار من لوحة المنصة' : null,
        ];
    }

    private function school(): Institution
    {
        return $this->context()->school();
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $extra
     */
    private function payload(mixed $data, array $meta = [], array $extra = [], int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $data, ...($meta === [] ? [] : ['meta' => $meta]), ...$extra], $status);
    }
}
