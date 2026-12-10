<?php

namespace App\Http\Middleware;

use App\Enums\InstitutionRole;
use App\Enums\InstitutionStatus;
use App\Enums\PortalRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Services\Portal\SchoolContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * School portal (`/portal/school/*`, `/portal/teacher/*`): picks the school the admin, staff member or
 * teacher works on, from
 * the memberships of the token's role. One school: that one. Several: the `X-Institution-Id`
 * header chooses, otherwise the first. Suspended schools and inactive memberships are refused.
 */
class ResolveSchool
{
    public function handle(Request $request, Closure $next): Response
    {
        $memberships = $request->user()->institutionMemberships()
            ->whereIn('role', match ($request->attributes->get('portal_role')) {
                PortalRole::Staff => InstitutionRole::assignableStaff(),
                PortalRole::Teacher => [InstitutionRole::Teacher],
                default => [InstitutionRole::SchoolAdmin],
            })
            ->where('status', UserStatus::Active)
            ->whereHas('institution', fn ($query) => $query->where('status', '!=', InstitutionStatus::Suspended))
            ->with('institution')
            ->orderBy('id')
            ->get();

        $wanted = $request->header('X-Institution-Id');
        $member = $wanted === null ? $memberships->first() : $memberships->firstWhere('institution_id', (int) $wanted);

        if ($member === null) {
            throw BusinessRuleException::make($memberships->isEmpty() ? 'PORTAL_NO_ACCESS' : 'FORBIDDEN', 403);
        }

        app()->instance(SchoolContext::class, new SchoolContext($member));

        return $next($request);
    }
}
