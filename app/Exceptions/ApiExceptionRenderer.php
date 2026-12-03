<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Turns every exception thrown under /api into the JSON:API `errors` format.
 */
class ApiExceptionRenderer
{
    public function __invoke(Throwable $exception, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        return match (true) {
            $exception instanceof BusinessRuleException => $this->respond($exception->status, [
                $this->error($exception->status, $exception->errorCode, $exception->detail()),
            ], $exception->meta),
            $exception instanceof ValidationException => $this->validation($exception),
            $exception instanceof AuthenticationException => $this->simple(401, 'UNAUTHENTICATED'),
            $exception instanceof AuthorizationException,
            $exception instanceof AccessDeniedHttpException,
            $exception instanceof MissingAbilityException => $this->simple(403, 'FORBIDDEN'),
            $exception instanceof ModelNotFoundException,
            $exception instanceof NotFoundHttpException => $this->simple(404, 'NOT_FOUND'),
            $exception instanceof ThrottleRequestsException => $this->simple(429, 'TOO_MANY_REQUESTS'),
            $exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 400 => $this->badRequest($exception),
            $exception instanceof HttpExceptionInterface => $this->simple($exception->getStatusCode(), 'HTTP_ERROR'),
            default => $this->serverError($exception),
        };
    }

    private function validation(ValidationException $exception): JsonResponse
    {
        $errors = [];

        foreach ($exception->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $errors[] = $this->error(422, 'VALIDATION_FAILED', $message, ['pointer' => '/'.str_replace('.', '/', $field)]);
            }
        }

        return $this->respond(422, $errors);
    }

    /**
     * Malformed input or a filter / sort / include the endpoint does not allow.
     */
    private function badRequest(HttpExceptionInterface $exception): JsonResponse
    {
        $detail = $exception->getMessage() !== '' ? $exception->getMessage() : __('errors.codes.BAD_REQUEST');

        return $this->respond(400, [$this->error(400, 'BAD_REQUEST', $detail)]);
    }

    private function simple(int $status, string $code): JsonResponse
    {
        return $this->respond($status, [$this->error($status, $code, __('errors.codes.'.$code))]);
    }

    private function serverError(Throwable $exception): JsonResponse
    {
        $detail = config('app.debug') ? $exception->getMessage() : __('errors.codes.SERVER_ERROR');

        return $this->respond(500, [$this->error(500, 'SERVER_ERROR', $detail)]);
    }

    /**
     * @param  array<string, string>|null  $source
     * @return array<string, mixed>
     */
    private function error(int $status, string $code, string $detail, ?array $source = null): array
    {
        return array_filter([
            'status' => (string) $status,
            'code' => $code,
            'title' => __('errors.titles.'.$status),
            'detail' => $detail,
            'source' => $source,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     * @param  array<string, mixed>  $meta
     */
    private function respond(int $status, array $errors, array $meta = []): JsonResponse
    {
        $body = ['errors' => $errors];

        if ($meta !== []) {
            $body['meta'] = $meta;
        }

        return new JsonResponse($body, $status, ['Content-Type' => 'application/vnd.api+json']);
    }
}
