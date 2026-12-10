<?php

namespace App\Http\Resources\Portal;

use App\Actions\School\ManageParents;
use App\Models\InstitutionGuardian;
use App\Services\Portal\ParentStatus;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolPermissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A guardian on the school's parents page. The children come from the controller (one query per
 * page) through the request attribute `parent_children`.
 *
 * @mixin InstitutionGuardian
 */
class ParentResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'parents';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $user = $this->guardian;
        $children = $this->children($request);

        return [
            'full_name' => $user->name,
            'email' => $user->email,
            'gender' => $user->gender,
            'avatar_initial' => mb_substr(trim((string) ($user->name ?? $user->email)), 0, 1),
            'children' => $children,
            'children_count' => count($children),
            'link_status' => ParentStatus::of($user, $this->resource),
            'last_login_at' => $user->last_active_at?->toIso8601String(),
            'has_activity' => ManageParents::hasActivity($user),
            'created_at' => $this->created_at?->toIso8601String(),
            'source' => $this->source->value,
            'is_new' => $this->created_at !== null && $this->created_at->gte(now()->subDays(7)),
        ];
    }

    /**
     * `available_actions`: what the app should show for this row (the server checks the same).
     *
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        if (! app()->bound(SchoolContext::class)) {
            return [];
        }

        $member = app(SchoolContext::class)->member;
        $can = fn (string $permission): bool => app(SchoolPermissions::class)->allows($member, $permission);
        $status = ParentStatus::of($this->guardian, $this->resource);
        $children = count($this->children($request));

        $actions = array_keys(array_filter([
            'view' => true,
            'edit' => $can(SchoolPermissions::PARENTS_UPDATE),
            'link_student' => $status !== 'disabled' && $can(SchoolPermissions::PARENTS_UPDATE),
            'unlink_student' => $children > 0 && $can(SchoolPermissions::PARENTS_UPDATE),
            'resend_invite' => in_array($status, ['invite_sent', 'pending_email'], true) && $can(SchoolPermissions::PARENTS_UPDATE),
            'revoke_invite' => $status === 'invite_sent' && $can(SchoolPermissions::PARENTS_UPDATE),
            'disable' => $status !== 'disabled' && $can(SchoolPermissions::PARENTS_DISABLE),
            'enable' => $this->status === InstitutionGuardian::DISABLED && $can(SchoolPermissions::PARENTS_DISABLE),
            'delete' => $children === 0 && ! ManageParents::hasActivity($this->guardian) && $can(SchoolPermissions::PARENTS_DELETE),
        ]));

        return ['available_actions' => $actions];
    }

    /**
     * @return list<array{student_id: int, student_name: string, link_status: string}>
     */
    private function children(Request $request): array
    {
        return (request()->attributes->get('parent_children') ?? [])[$this->guardian_id] ?? [];
    }
}
