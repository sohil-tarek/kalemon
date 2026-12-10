<?php

namespace App\Http\Resources\Portal;

use App\Enums\InstitutionRole;
use App\Enums\MemberSource;
use App\Enums\UserStatus;
use App\Models\InstitutionMember;
use App\Queries\School\StaffQuery;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolPermissions;
use App\Services\Portal\StaffScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A staff member as the school's staff page shows it.
 *
 * @mixin InstitutionMember
 */
class StaffResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'staff';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $name = (string) $this->user?->name;

        return [
            'full_name' => $name,
            'email' => $this->user?->email,
            'gender' => $this->user?->gender,
            'avatar_initial' => mb_substr(trim(preg_replace('/^(أ\.|د\.|م\.)\s*/u', '', $name)), 0, 1),
            'role' => $this->role->staffValue(),
            'role_label' => $this->role->label(),
            'scope' => StaffScope::present($this->resource),
            'delegated_permissions' => app(SchoolPermissions::class)->delegations($this->resource),
            'has_all_permissions' => $this->has_all_permissions,
            'status' => $this->statusValue(),
            'last_login_at' => $this->user?->last_active_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'source' => $this->source->value,
            'is_new' => $this->created_at !== null && $this->created_at->gte(now()->subDays(7)),
        ];
    }

    /**
     * What the current user may do with this row (the server enforces the same rules).
     *
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        if (! app()->bound(SchoolContext::class)) {
            return [];
        }

        $context = app(SchoolContext::class);
        $actor = $context->member;
        $permissions = app(SchoolPermissions::class);
        $platform = $this->role === InstitutionRole::SchoolAdmin || $this->source === MemberSource::PlatformPanel;
        $self = $this->resource->is($actor);
        $manageable = ! $platform && $this->role->rank() <= $actor->role->rank();
        $disabled = $this->status === UserStatus::Suspended;

        if (! $request->attributes->has('active_full_permissions')) {
            $request->attributes->set('active_full_permissions', app(StaffQuery::class)->activeFullPermissions($context->school()));
        }
        $lastFull = $this->has_all_permissions && $this->status === UserStatus::Active && $request->attributes->get('active_full_permissions') <= 1;

        return ['can' => [
            'update' => $manageable && $permissions->allows($actor, SchoolPermissions::STAFF_UPDATE),
            'change_role' => $manageable && ! $self && $permissions->allows($actor, SchoolPermissions::STAFF_UPDATE),
            'disable' => $manageable && ! $self && ! $disabled && ! $lastFull && $permissions->allows($actor, SchoolPermissions::STAFF_DISABLE),
            'enable' => $manageable && ! $self && $disabled && $permissions->allows($actor, SchoolPermissions::STAFF_DISABLE),
            'delete' => $manageable && ! $self && ! $lastFull && $this->user?->last_active_at === null && $permissions->allows($actor, SchoolPermissions::STAFF_DELETE),
        ], 'managed_by_platform' => $platform];
    }

    private function statusValue(): string
    {
        if ($this->status === UserStatus::Suspended) {
            return 'disabled';
        }

        return $this->user?->last_active_at === null ? 'never_logged_in' : 'active';
    }
}
