<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Queries\DashboardQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The platform home page: numbers, course health, decision queue and recent activity.
 * Every platform role can see it (only the owner sees access / team activity).
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardQuery $dashboard): JsonResponse
    {
        abort_unless($request->user()->isPlatformUser(), 403);

        return new JsonResponse(['meta' => $dashboard->get($request->user())], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
