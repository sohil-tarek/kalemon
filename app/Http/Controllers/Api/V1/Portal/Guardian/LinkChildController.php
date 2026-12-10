<?php

namespace App\Http\Controllers\Api\V1\Portal\Guardian;

use App\Http\Controllers\Controller;
use App\Services\Portal\LinkCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Guardian dashboard: link another child with the one-time code the school gave the family.
 */
class LinkChildController extends Controller
{
    public function __invoke(Request $request, LinkCodes $codes): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']], [], ['code' => __('school.link_code')]);

        $learner = $codes->redeem($request->user(), $request->string('code')->value());

        return new JsonResponse(['data' => [
            'type' => 'children',
            'id' => (string) $learner->id,
            'attributes' => [
                'learner_id' => $learner->id,
                'name' => $learner->name,
                'institution' => ['id' => $learner->institution->id, 'name' => $learner->institution->name],
            ],
        ]], 201, ['Content-Type' => 'application/vnd.api+json']);
    }
}
