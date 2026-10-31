<?php

namespace App\Shared\Exceptions;

use App\Shared\MultiTenancy\Exceptions\TenantNotIdentifiedException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders every exception as one error shape:
 * { "error": { "code": "snake_case_code", "message": "...", "details": { ... } } }
 */
class ApiErrorRenderer
{
    public function __invoke(Throwable $e, Request $request): JsonResponse
    {
        [$status, $code, $message, $details] = $this->describe($e);

        $error = ['code' => $code, 'message' => $message];

        if ($details !== []) {
            $error['details'] = $details;
        }

        return new JsonResponse(['error' => $error], $status, $this->headers($e));
    }

    /**
     * @return array{0: int, 1: string, 2: string, 3: array<string, mixed>}
     */
    private function describe(Throwable $e): array
    {
        return match (true) {
            $e instanceof BusinessException => [$e->status, $e->errorCode, $e->getMessage(), $e->details],
            $e instanceof TenantNotIdentifiedException => [400, 'tenant_not_identified', $e->getMessage(), []],
            $e instanceof ValidationException => [422, 'validation_failed', 'The given data was invalid.', ['fields' => $e->errors()]],
            $e instanceof AuthenticationException => [401, 'unauthenticated', 'Authentication is required.', []],
            $e instanceof AuthorizationException => [403, 'forbidden', 'This action is not permitted.', []],
            $e instanceof ModelNotFoundException => [404, 'not_found', 'The resource was not found.', []],
            $e instanceof HttpExceptionInterface => $this->describeHttp($e),
            default => [500, 'server_error', config('app.debug') ? $e->getMessage() : 'Server error.', []],
        };
    }

    /**
     * @return array{0: int, 1: string, 2: string, 3: array<string, mixed>}
     */
    private function describeHttp(HttpExceptionInterface $e): array
    {
        return match ($e->getStatusCode()) {
            403 => [403, 'forbidden', 'This action is not permitted.', []],
            404 => [404, 'not_found', 'The resource was not found.', []],
            405 => [405, 'method_not_allowed', 'The HTTP method is not allowed.', []],
            429 => [429, 'too_many_requests', 'Too many requests.', []],
            default => [$e->getStatusCode(), 'http_error', $e->getMessage() !== '' ? $e->getMessage() : 'HTTP error.', []],
        };
    }

    /**
     * @return array<string, string>
     */
    private function headers(Throwable $e): array
    {
        return $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];
    }
}
