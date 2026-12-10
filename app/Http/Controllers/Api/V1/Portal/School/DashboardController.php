<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Http\Controllers\Controller;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolDashboard;
use Illuminate\Http\JsonResponse;

/**
 * School portal · home (/school): one document for the whole page, and the live «يحتاج قرارك»
 * cards on their own so they can be refreshed alone.
 */
class DashboardController extends Controller
{
    public function __construct(private SchoolDashboard $dashboard) {}

    public function show(): JsonResponse
    {
        $context = app(SchoolContext::class);

        return new JsonResponse(['data' => [
            'type' => 'school-dashboard',
            'id' => (string) $context->schoolId(),
            'attributes' => [
                ...$this->dashboard->build($context->school(), $context->member),
                'needs_your_decision' => $this->dashboard->pending($context->school(), $context->member),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function pending(): JsonResponse
    {
        $context = app(SchoolContext::class);

        return new JsonResponse(['data' => $this->dashboard->pending($context->school(), $context->member)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
