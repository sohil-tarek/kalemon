<?php

namespace App\Http\Middleware;

use App\Exceptions\BusinessRuleException;
use App\Services\Portal\PortalAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * School portal routes: the token must carry a portal role (chosen at login). With arguments,
 * only those roles pass, e.g. `portal.role:teacher,school_admin`.
 */
class EnsurePortalRole
{
    public function __construct(private PortalAccess $access) {}

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $role = $request->user() === null ? null : $this->access->roleOfToken($request->user());

        if ($role === null || ($roles !== [] && ! in_array($role->value, $roles, true))) {
            throw BusinessRuleException::make('FORBIDDEN', 403);
        }

        $request->attributes->set('portal_role', $role);

        return $next($request);
    }
}
