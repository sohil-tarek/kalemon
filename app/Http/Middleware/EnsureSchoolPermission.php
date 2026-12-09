<?php

namespace App\Http\Middleware;

use App\Exceptions\BusinessRuleException;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolPermissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `school.can:students.create` — asks SchoolPermissions (the roles hook) before the action runs.
 */
class EnsureSchoolPermission
{
    public function __construct(private SchoolPermissions $permissions) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        if (! $this->permissions->allows(app(SchoolContext::class)->member, $permission)) {
            throw BusinessRuleException::make('FORBIDDEN', 403);
        }

        return $next($request);
    }
}
