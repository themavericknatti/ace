<?php

namespace Ace;

use InvalidArgumentException;

final class ProblemDetails
{
    public static function send(ApiException $exception, ?string $instance = null): JsonResponse
    {
        return self::render(
            status: $exception->httpStatus,
            code: $exception->errorCode,
            detail: $exception->detail,
            errors: $exception->errors,
            meta: $exception->meta,
            title: $exception->title,
            headers: $exception->headers,
            instance: $instance,
        );
    }

    /**
     * @param array<string, mixed> $errors
     * @param array<string, mixed> $meta
     * @param array<string, string|int|float> $headers
     */
    public static function render(
        int $status,
        string $code,
        string $detail,
        array $errors = [],
        array $meta = [],
        ?string $title = null,
        array $headers = [],
        ?string $instance = null,
    ): JsonResponse {
        if ($status < 400 || $status > 599) {
            throw new InvalidArgumentException('Problem Details status must be between 400 and 599.');
        }

        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $code)) {
            throw new InvalidArgumentException('Problem Details code must contain only letters, numbers, dots, underscores, and hyphens.');
        }

        $application = Application::$app ?? null;
        $requestId = RequestContext::current()->requestId;
        if ($requestId === '') {
            $requestId = bin2hex(random_bytes(12));
        }

        $instance ??= $application?->request->getPath() ?? '/';
        $configuredBaseUrl = $application?->config['api']['problem_base_url']
            ?? $_ENV['API_PROBLEM_BASE_URL']
            ?? getenv('API_PROBLEM_BASE_URL');
        $baseUrl = is_string($configuredBaseUrl) && trim($configuredBaseUrl) !== ''
            ? trim($configuredBaseUrl)
            : 'urn:ace:problems';
        $baseUrl = rtrim($baseUrl, '/');
        $slug = strtolower(str_replace('_', '-', $code));

        $payload = [
            'type' => $baseUrl . '/' . $slug,
            'title' => $title ?? ucwords(strtolower(str_replace('_', ' ', $code))),
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
            'instance' => $instance,
        ];

        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        $payload['meta'] = array_merge($meta, ['request_id' => $requestId]);

        $responseHeaders = [
            'Content-Type' => 'application/problem+json; charset=utf-8',
            'X-Request-ID' => $requestId,
        ];
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $value = (string) $value;
            if ($name === '' || preg_match('/[^!#$%&\'*+.^_`|~0-9A-Za-z-]/', $name) || strpbrk($value, "\r\n") !== false) {
                throw new InvalidArgumentException('Problem Details headers must use valid names and values.');
            }

            if (strcasecmp($name, 'Content-Type') === 0 || strcasecmp($name, 'X-Request-ID') === 0) {
                continue;
            }

            $responseHeaders[$name] = $value;
        }

        return new JsonResponse(
            $payload,
            $status,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
            $responseHeaders,
        );
    }
}