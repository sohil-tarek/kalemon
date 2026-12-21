<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Actions\School\JoinGroupByPromoCode;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Student dashboard: enter a group's promo code to join the school and that group.
 */
class PromoCodeController extends Controller
{
    public function __invoke(Request $request, JoinGroupByPromoCode $join): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:16'],
        ]);

        $learner = $request->user()->learner()->firstOrFail();
        $group = $join->handle($learner, $data['code']);

        return new JsonResponse(['data' => [
            'type' => 'groups',
            'id' => (string) $group->id,
            'attributes' => [
                'name' => $group->name,
                'course_id' => $group->course_id,
                'institution' => [
                    'id' => $group->institution_id,
                    'name' => $group->institution?->name,
                ],
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
