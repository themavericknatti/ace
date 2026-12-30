<?php

namespace Ace;

/**
 * In-process HTTP client that exercises an application's normal request pipeline.
 */
final class HttpTestClient
{
    public function __construct(private readonly Application $app)
    {
    }

    public function request(string $method, string $uri, mixed $body = null, array $headers = []): HttpTestResponse
    {
        $previousServer = $_SERVER;
        $previousGet = $_GET;
        $previousPost = $_POST;
        $previousCookie = $_COOKIE;
        $previousFiles = $_FILES;
        $previousStatusCode = http_response_code();

        try {
            $parts = parse_url($uri);
            if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
                throw new \InvalidArgumentException('HTTP test requests must use a relative URI.');
            }

            $path = (string) ($parts['path'] ?? '/');
            parse_str((string) ($parts['query'] ?? ''), $_GET);
            $_POST = [];
            $_COOKIE = $previousCookie;
            $_FILES = [];

            $method = strtoupper(trim($method));
            $_SERVER['REQUEST_METHOD'] = $method;
            $_SERVER['REQUEST_URI'] = $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $_SERVER['SCRIPT_NAME'] = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
            $_SERVER['CONTENT_TYPE'] = '';
            $_SERVER['CONTENT_LENGTH'] = '0';

            $requestHeaders = [];
            foreach ($headers as $name => $value) {
                $requestHeaders[strtolower((string) $name)] = (string) $value;
            }

            $contentType = $requestHeaders['content-type'] ?? '';
            $rawBody = '';
            if ($body !== null) {
                if (is_array($body) && $this->isJsonMediaType($contentType)) {
                    $rawBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                } elseif (is_array($body)) {
                    $rawBody = http_build_query($body);
                    if ($contentType === '') {
                        $contentType = 'application/x-www-form-urlencoded';
                    }
                    if ($method === 'POST') {
                        $_POST = $body;
                    }
                } else {
                    $rawBody = (string) $body;
                }
            }

            if ($contentType !== '') {
                $_SERVER['CONTENT_TYPE'] = $contentType;
            }
            $_SERVER['CONTENT_LENGTH'] = (string) strlen($rawBody);

            foreach ($requestHeaders as $name => $value) {
                $serverName = strtoupper(str_replace('-', '_', $name));
                if ($serverName !== 'CONTENT_TYPE' && $serverName !== 'CONTENT_LENGTH') {
                    $serverName = 'HTTP_' . $serverName;
                }
                $_SERVER[$serverName] = $value;
            }

            $request = new Request();
            $request->setRawRequestContent($rawBody);
            $response = new Response();
            $requestId = $requestHeaders['x-request-id'] ?? bin2hex(random_bytes(16));
            if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $requestId)) {
                $requestId = bin2hex(random_bytes(16));
            }

            $this->app->request = $request;
            $this->app->response = $response;
            $this->app->requestId = $requestId;
            $this->app->requestContext = RequestContext::reset($requestId, $request);
            $this->app->controller = new Controller($request, $response);
            $this->app->router->request = $request;
            $this->app->router->response = $response;
            $this->app->container->instance(Request::class, $request);
            $this->app->container->instance(RequestContext::class, $this->app->requestContext);
            $this->app->container->instance(Response::class, $response);
            $this->app->container->instance(Router::class, $this->app->router);
            $response->setStatusCode(200);
            $response->setHeader('X-Request-ID', $requestId);
            Logger::setRequestId($requestId);

            $content = $this->app->runForTest();
            return new HttpTestResponse($response->getStatusCode(), $response->getHeaders(), $content);
        } finally {
            $_SERVER = $previousServer;
            $_GET = $previousGet;
            $_POST = $previousPost;
            $_COOKIE = $previousCookie;
            $_FILES = $previousFiles;
            if (is_int($previousStatusCode)) {
                http_response_code($previousStatusCode);
            }
        }
    }

    public function get(string $uri, array $headers = []): HttpTestResponse
    {
        return $this->request('GET', $uri, null, $headers);
    }

    public function head(string $uri, array $headers = []): HttpTestResponse
    {
        return $this->request('HEAD', $uri, null, $headers);
    }

    public function options(string $uri, array $headers = []): HttpTestResponse
    {
        return $this->request('OPTIONS', $uri, null, $headers);
    }

    public function post(string $uri, mixed $body = [], array $headers = []): HttpTestResponse
    {
        return $this->request('POST', $uri, $body, $headers);
    }

    public function put(string $uri, mixed $body = [], array $headers = []): HttpTestResponse
    {
        return $this->request('PUT', $uri, $body, $headers);
    }

    public function patch(string $uri, mixed $body = [], array $headers = []): HttpTestResponse
    {
        return $this->request('PATCH', $uri, $body, $headers);
    }

    public function delete(string $uri, mixed $body = null, array $headers = []): HttpTestResponse
    {
        return $this->request('DELETE', $uri, $body, $headers);
    }

    public function getJson(string $uri, array $headers = []): HttpTestResponse
    {
        return $this->request('GET', $uri, null, $this->jsonHeaders($headers));
    }

    public function headJson(string $uri, array $headers = []): HttpTestResponse
    {
        return $this->request('HEAD', $uri, null, $this->jsonHeaders($headers));
    }

    public function optionsJson(string $uri, array $headers = []): HttpTestResponse
    {
        return $this->request('OPTIONS', $uri, null, $this->jsonHeaders($headers));
    }

    public function postJson(string $uri, mixed $body = [], array $headers = []): HttpTestResponse
    {
        return $this->request('POST', $uri, $body, $this->jsonHeaders($headers));
    }

    public function putJson(string $uri, mixed $body = [], array $headers = []): HttpTestResponse
    {
        return $this->request('PUT', $uri, $body, $this->jsonHeaders($headers));
    }

    public function patchJson(string $uri, mixed $body = [], array $headers = []): HttpTestResponse
    {
        return $this->request('PATCH', $uri, $body, $this->jsonHeaders($headers));
    }

    public function deleteJson(string $uri, mixed $body = null, array $headers = []): HttpTestResponse
    {
        return $this->request('DELETE', $uri, $body, $this->jsonHeaders($headers));
    }

    private function jsonHeaders(array $headers): array
    {
        $headers['Accept'] = $headers['Accept'] ?? 'application/json';
        $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';
        return $headers;
    }

    private function isJsonMediaType(string $contentType): bool
    {
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        return $mediaType === 'application/json'
            || (str_starts_with($mediaType, 'application/') && str_ends_with($mediaType, '+json'));
    }
}