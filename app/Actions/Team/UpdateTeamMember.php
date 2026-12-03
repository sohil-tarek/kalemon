<?php

namespace App\Actions\Team;

use App\Actions\Team\Concerns\GuardsOwnership;
use App\Enums\AuditCategory;
use App\Enums\PlatformRole;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Renames a team member and/or changes their role.
 */
class UpdateTeamMember
{
    use GuardsOwnership;

    /**
     * @param  array{name?: string, platform_role?: PlatformRole}  $changes
     */
    public function handle(User $member, array $changes): User
    {
        $roleChanges = isset($changes['platform_role']) && $changes['platform_role'] !== $member->platform_role;

        if ($roleChanges) {
            $this->ensureNotSelf($member);
            $this->ensureAnotherActiveOwnerRemains($member);
        }

        return DB::transaction(function () use ($member, $changes): User {
            $member->fill($changes);
            $dirty = $member->getDirty();

            if ($dirty === []) {
                return $member;
            }

            $before = collect($dirty)->mapWithKeys(fn (mixed $value, string $key): array => [$key => $this->plain($member->getOriginal($key))])->all();
            $member->save();
            $after = collect($dirty)->keys()->mapWithKeys(fn (string $key): array => [$key => $this->plain($member->{$key})])->all();

            $action = array_key_exists('platform_role', $dirty) ? 'team.member_role_changed' : 'team.member_updated';
            Audit::record($action, AuditCategory::Team, $member, $member->name, ['before' => $before, 'after' => $after]);

            return $member;
        });
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }
}
