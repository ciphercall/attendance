<?php

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Canonical error envelope for every API response.
 *
 * { success: false, code: MACHINE_CODE, message: one human sentence,
 *   errors?: { field: [msg] }, request_id: "..." }
 *
 * The HTTP status is authoritative; the frontend never parses prose.
 */
class ApiError
{
    public const VALIDATION_FAILED = 'VALIDATION_FAILED';
    public const INVALID_CREDENTIALS = 'INVALID_CREDENTIALS';
    public const ACCOUNT_INACTIVE = 'ACCOUNT_INACTIVE';
    public const UNAUTHENTICATED = 'UNAUTHENTICATED';
    public const TOKEN_EXPIRED = 'TOKEN_EXPIRED';
    public const TOKEN_INVALID = 'TOKEN_INVALID';
    public const TOKEN_MISSING = 'TOKEN_MISSING';
    public const FORBIDDEN = 'FORBIDDEN';
    public const NOT_FOUND = 'NOT_FOUND';
    public const CONFLICT = 'CONFLICT';
    public const RATE_LIMITED = 'RATE_LIMITED';
    public const PAYLOAD_TOO_LARGE = 'PAYLOAD_TOO_LARGE';
    public const STORAGE_WRITE_FAILED = 'STORAGE_WRITE_FAILED';
    public const STORAGE_UNLINKED = 'STORAGE_UNLINKED';
    public const IMAGE_ENGINE_UNAVAILABLE = 'IMAGE_ENGINE_UNAVAILABLE';
    public const UPSTREAM_UNAVAILABLE = 'UPSTREAM_UNAVAILABLE';
    public const PARTIAL_FAILURE = 'PARTIAL_FAILURE';
    public const SERVER_ERROR = 'SERVER_ERROR';

    private static ?string $requestId = null;

    public static function requestId(): string
    {
        return self::$requestId ??= (string) Str::uuid();
    }

    public static function make(
        string $code,
        string $message,
        int $status,
        array $errors = [],
        array $meta = []
    ): JsonResponse {
        $payload = [
            'success' => false,
            'code' => $code,
            'message' => $message,
            'request_id' => self::requestId(),
        ];

        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return response()
            ->json($payload, $status)
            ->header('X-Request-ID', self::requestId());
    }

    public static function from(
        Throwable $e,
        string $code = self::SERVER_ERROR,
        ?string $message = null,
        int $status = 500
    ): JsonResponse {
        report($e);

        return self::make(
            $code,
            $message ?? 'Something went wrong on our side. Reference: '.self::requestId(),
            $status
        );
    }

    public static function validation(ValidationException $e): JsonResponse
    {
        $errors = $e->errors();

        return self::make(
            self::VALIDATION_FAILED,
            self::firstMessage($errors) ?: 'The submitted data is invalid.',
            422,
            $errors
        );
    }

    public static function unauthorized(
        string $code = self::UNAUTHENTICATED,
        string $message = 'Your session has expired. Please sign in again.'
    ): JsonResponse {
        return self::make($code, $message, 401);
    }

    public static function forbidden(?string $permission = null): JsonResponse
    {
        return self::make(
            self::FORBIDDEN,
            $permission
                ? "You do not have permission to perform this action ({$permission})."
                : 'You do not have permission to perform this action.',
            403
        );
    }

    public static function notFound(string $message = 'The requested record was not found.'): JsonResponse
    {
        return self::make(self::NOT_FOUND, $message, 404);
    }

    public static function conflict(string $code, string $message): JsonResponse
    {
        return self::make($code, $message, 409);
    }

    public static function tooLarge(int $maxMb = 0): JsonResponse
    {
        return self::make(
            self::PAYLOAD_TOO_LARGE,
            $maxMb > 0
                ? "The uploaded file is too large (limit {$maxMb} MB)."
                : 'The uploaded file is too large.',
            413
        );
    }

    public static function rateLimited(): JsonResponse
    {
        return self::make(self::RATE_LIMITED, 'Too many requests. Please wait a moment and try again.', 429);
    }

    public static function upstream(string $what = 'An external service'): JsonResponse
    {
        return self::make(
            self::UPSTREAM_UNAVAILABLE,
            "{$what} is currently unreachable. Please try again shortly.",
            502
        );
    }

    public static function storage(Throwable $e, string $code = self::STORAGE_WRITE_FAILED): JsonResponse
    {
        report($e);

        $message = $code === self::STORAGE_UNLINKED
            ? 'File storage is not linked on the server. Please contact support (storage:health).'
            : 'The file could not be saved on the server. Please contact support.';

        return self::make($code, $message, 507);
    }

    public static function partial(array $warnings, string $message = 'The request completed with warnings.'): JsonResponse
    {
        return self::make(self::PARTIAL_FAILURE, $message, 207, [], ['warnings' => $warnings]);
    }

    /**
     * Global render hook: map any throwable to the canonical envelope.
     */
    public static function handle(Throwable $e, Request $request): ?JsonResponse
    {
        if (! ($request->is('api/*') || $request->expectsJson())) {
            return null;
        }

        if ($e instanceof ValidationException) {
            return self::validation($e);
        }

        if ($e instanceof AuthenticationException) {
            return self::unauthorized();
        }

        if ($e instanceof AuthorizationException) {
            return self::forbidden();
        }

        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return self::notFound($e instanceof ModelNotFoundException
                ? 'The requested record was not found or was deleted.'
                : 'The requested endpoint was not found.');
        }

        if ($e instanceof HttpResponseException) {
            $response = $e->getResponse();
            $status = $response->getStatusCode();

            return self::make(self::codeForStatus($status), self::messageForStatus($status), $status);
        }

        if ($e instanceof StorageUnlinkedException) {
            return self::storage($e, self::STORAGE_UNLINKED);
        }

        if ($e instanceof StorageWriteFailedException) {
            return self::storage($e);
        }

        if ($e instanceof ImageEngineUnavailableException) {
            report($e);

            return self::make(
                self::IMAGE_ENGINE_UNAVAILABLE,
                'The server could not process the image. Please contact support.',
                500
            );
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return self::make(self::codeForStatus($status), self::messageForStatus($status), $status);
        }

        return self::from($e);
    }

    public static function codeForStatus(int $status): string
    {
        return match (true) {
            $status === 401 => self::UNAUTHENTICATED,
            $status === 403 => self::FORBIDDEN,
            $status === 404 => self::NOT_FOUND,
            $status === 409 => self::CONFLICT,
            $status === 413 => self::PAYLOAD_TOO_LARGE,
            $status === 419 => 'CSRF_TOKEN_MISMATCH',
            $status === 422 => self::VALIDATION_FAILED,
            $status === 429 => self::RATE_LIMITED,
            $status === 507 => self::STORAGE_WRITE_FAILED,
            $status >= 500 => self::SERVER_ERROR,
            default => 'REQUEST_FAILED',
        };
    }

    public static function messageForStatus(int $status): string
    {
        return match (true) {
            $status === 401 => 'Your session has expired. Please sign in again.',
            $status === 403 => 'You do not have permission to perform this action.',
            $status === 404 => 'The requested resource was not found.',
            $status === 405 => 'That action is not allowed on this resource.',
            $status === 409 => 'The record was changed by someone else. Reload and try again.',
            $status === 413 => 'The uploaded file is too large.',
            $status === 419 => 'Your session expired while the page was open. Please reload and try again.',
            $status === 422 => 'The submitted data is invalid.',
            $status === 429 => 'Too many requests. Please wait a moment and try again.',
            $status === 503 => 'The service is temporarily unavailable. Please try again shortly.',
            $status === 507 => 'The server could not store the file (storage full or not writable).',
            $status >= 500 => 'Something went wrong on our side. Please try again; if it persists, contact support.',
            default => 'The request could not be completed.',
        };
    }

    private static function firstMessage(array $errors): ?string
    {
        foreach ($errors as $messages) {
            if (is_array($messages) && isset($messages[0])) {
                return (string) $messages[0];
            }
            if (is_string($messages) && $messages !== '') {
                return $messages;
            }
        }

        return null;
    }
}
