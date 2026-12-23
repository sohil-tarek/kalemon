<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Models\Learner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait StudentJson
{
    /**
     * @param  array<string, mixed>  $meta
     */
    protected function json(string $type, string|int $id, array $attributes, array $meta = [], int $status = 200): JsonResponse
    {
        $payload = ['data' => ['type' => $type, 'id' => (string) $id, 'attributes' => $attributes]];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return new JsonResponse($payload, $status, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * @param  list<array{type: string, id: string, attributes: array<string, mixed>}>  $rows
     * @param  array<string, mixed>  $meta
     */
    protected function list(array $rows, array $meta = [], int $status = 200): JsonResponse
    {
        $payload = ['data' => $rows];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return new JsonResponse($payload, $status, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{type: string, id: string, attributes: array<string, mixed>}
     */
    protected function row(string $type, string|int $id, array $attributes): array
    {
        return ['type' => $type, 'id' => (string) $id, 'attributes' => $attributes];
    }

    protected function learner(Request $request): Learner
    {
        return $request->user()->learner()->firstOrFail();
    }
}
