<?php

namespace Tests\Unit;

use Ace\ApiException;
use PHPUnit\Framework\TestCase;

class ApiExceptionTest extends TestCase
{
    public function test_validation_and_invalid_query_factories_preserve_errors(): void
    {
        $validation = ApiException::validation(['email' => ['Email is required.']]);
        $query = ApiException::invalidQuery('The page parameter must be a positive integer.', ['page' => ['Must be positive.']]);

        $this->assertSame(422, $validation->httpStatus);
        $this->assertSame('VALIDATION_ERROR', $validation->errorCode);
        $this->assertSame('The submitted data is invalid.', $validation->detail);
        $this->assertSame(['email' => ['Email is required.']], $validation->errors);
        $this->assertSame('Validation Error', $validation->title);
        $this->assertSame(422, $query->httpStatus);
        $this->assertSame('INVALID_QUERY_PARAMETER', $query->errorCode);
        $this->assertSame(['page' => ['Must be positive.']], $query->errors);
    }

    public function test_authentication_and_resource_factories_allow_custom_details(): void
    {
        $unauthorized = ApiException::unauthorized('TOKEN_EXPIRED', 'Your access token has expired.');
        $forbidden = ApiException::forbidden('ACCOUNT_RESTRICTED', 'This account cannot perform that action.');
        $notFound = ApiException::notFound('The requested book was not found.');
        $badRequest = ApiException::badRequest('The request body is malformed.');

        $this->assertSame([401, 'TOKEN_EXPIRED', 'Unauthorized'], [$unauthorized->httpStatus, $unauthorized->errorCode, $unauthorized->title]);
        $this->assertSame('Your access token has expired.', $unauthorized->detail);
        $this->assertSame([403, 'ACCOUNT_RESTRICTED', 'Forbidden'], [$forbidden->httpStatus, $forbidden->errorCode, $forbidden->title]);
        $this->assertSame([404, 'NOT_FOUND', 'The requested book was not found.'], [$notFound->httpStatus, $notFound->errorCode, $notFound->detail]);
        $this->assertSame([400, 'BAD_REQUEST', 'The request body is malformed.'], [$badRequest->httpStatus, $badRequest->errorCode, $badRequest->detail]);
    }

    public function test_conflict_and_rate_limit_factories_include_meta_and_headers(): void
    {
        $conflict = ApiException::conflict('DUPLICATE_BOOK', 'A book with this ISBN already exists.', ['isbn' => '9780000000000']);
        $rateLimited = ApiException::rateLimited(30);
        $minimumRateLimit = ApiException::rateLimited(0);

        $this->assertSame(409, $conflict->httpStatus);
        $this->assertSame('DUPLICATE_BOOK', $conflict->errorCode);
        $this->assertSame(['isbn' => '9780000000000'], $conflict->meta);
        $this->assertSame(429, $rateLimited->httpStatus);
        $this->assertSame(['Retry-After' => '30'], $rateLimited->headers);
        $this->assertSame(['Retry-After' => '1'], $minimumRateLimit->headers);
    }

    public function test_constructor_rejects_invalid_status_and_error_code(): void
    {
        try {
            new ApiException(399, 'INVALID_STATUS', 'Invalid status.');
            $this->fail('Expected an invalid status to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('API exception status must be between 400 and 599.', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        new ApiException(400, 'INVALID CODE', 'Invalid code.');
    }
}