<?php

namespace Ace;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $errors
     * @param array<string, mixed> $meta
     * @param array<string, string|int|float> $headers
     */
    public function __construct(
        public readonly int $httpStatus,
        public readonly string $errorCode,
        public readonly string $detail,
        public readonly array $errors = [],
        public readonly array $meta = [],
        public readonly ?string $title = null,
        public readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        if ($httpStatus < 400 || $httpStatus > 599) {
            throw new InvalidArgumentException('API exception status must be between 400 and 599.');
        }

        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $errorCode)) {
            throw new InvalidArgumentException('API exception error code must contain only letters, numbers, dots, underscores, and hyphens.');
        }

        parent::__construct($detail, $httpStatus, $previous);
    }

    /** @param array<string, mixed> $errors */
    public static function validation(array $errors, string $detail = 'The submitted data is invalid.'): self
    {
        return new self(422, 'VALIDATION_ERROR', $detail, $errors, title: 'Validation Error');
    }

    /** @param array<string, mixed> $errors */
    public static function invalidQuery(string $detail, array $errors = []): self
    {
        return new self(422, 'INVALID_QUERY_PARAMETER', $detail, $errors, title: 'Invalid Query Parameter');
    }

    public static function unauthorized(string $code = 'UNAUTHENTICATED', string $detail = 'Authentication required.'): self
    {
        return new self(401, $code, $detail, title: 'Unauthorized');
    }

    public static function forbidden(string $code = 'FORBIDDEN', string $detail = 'You do not have permission to perform this action.'): self
    {
        return new self(403, $code, $detail, title: 'Forbidden');
    }

    public static function notFound(string $detail = 'The requested resource was not found.'): self
    {
        return new self(404, 'NOT_FOUND', $detail, title: 'Not Found');
    }

    /** @param array<string, mixed> $meta */
    public static function conflict(string $code, string $detail, array $meta = []): self
    {
        return new self(409, $code, $detail, meta: $meta, title: 'Conflict');
    }

    public static function rateLimited(int $retryAfter = 60, string $detail = 'Too many requests. Please try again later.'): self
    {
        return new self(
            429,
            'RATE_LIMITED',
            $detail,
            headers: ['Retry-After' => (string) max(1, $retryAfter)],
            title: 'Too Many Requests',
        );
    }

    public static function badRequest(string $detail = 'Malformed request.'): self
    {
        return new self(400, 'BAD_REQUEST', $detail, title: 'Bad Request');
    }
}