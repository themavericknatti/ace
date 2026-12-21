<?php

namespace Ace;

class Request
{
    protected ?string $rawRequestContent = null;
    protected ?array $cachedBody = null;
    protected ?array $cachedRawBody = null;
    protected ?array $cachedQuery = null;
    /**
     * The validated API key record (set by ApiKeyMiddleware)
     */
    protected ?array $apiKeyRecord = null;

    /**
     * Store the validated API key record.
     * Called by ApiKeyMiddleware after successful validation.
     */
    public function setApiKey(array $record): void
    {
        $this->apiKeyRecord = $record;
    }

    /**
     * Get the validated API key record.
     *
     * @return array|null The key record or null if not an API request
     */
    public function apiKey(): ?array
    {
        return $this->apiKeyRecord;
    }

    /**
     * Get the API key name (convenience method).
     */
    public function apiKeyName(): ?string
    {
        return $this->apiKeyRecord['name'] ?? null;
    }

    /**
     * Check if the authenticated API key has a specific permission.
     */
    public function hasPermission(string $permission): bool
    {
        if (!$this->apiKeyRecord) {
            return false;
        }

        return \Ace\ApiKey::hasPermission($this->apiKeyRecord, $permission);
    }

    /**
     * Get the relative request path, stripping base subdirectories and query params
     */
    public function getPath(): string
    {
        $path = $_SERVER['REQUEST_URI'] ?? '/';

        // Remove query parameters
        $position = strpos($path, '?');
        if ($position !== false) {
            $path = substr($path, 0, $position);
        }

        // Auto-detect and strip subdirectory path (e.g. /mvc/public/)
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? ''; // e.g., /mvc/public/index.php
        $baseDir = dirname($scriptName);       // e.g., /mvc/public

        // Normalize backslashes to forward slashes just in case
        $baseDir = str_replace('\\', '/', $baseDir);

        if ($baseDir !== '/' && !empty($baseDir)) {
            if (strpos($path, $baseDir) === 0) {
                $path = substr($path, strlen($baseDir));
            } elseif (str_ends_with($baseDir, '/public')) {
                $parentBase = substr($baseDir, 0, -7);
                if ($parentBase !== '' && strpos($path, $parentBase) === 0) {
                    $path = substr($path, strlen($parentBase));
                }
            }
        }

        // Strip index.php if present at the start of the path
        if (str_starts_with($path, '/index.php')) {
            $path = (string) substr($path, 10);
        }

        // Ensure path starts with a slash
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        // Return '/' for root, otherwise strip trailing slash to match routes consistently
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        return $path;
    }

    /**
     * Alias for getPath()
     */
    public function path(): string
    {
        return $this->getPath();
    }

    /**
     * Get HTTP request method (e.g. 'get', 'post')
     * Supports form method spoofing via _method hidden field for PUT/PATCH/DELETE
     */
    public function method(): string
    {
        $method = strtolower($_SERVER['REQUEST_METHOD'] ?? 'get');

        // Support form method spoofing: <input type="hidden" name="_method" value="PUT">
        if ($method === 'post') {
            $spoofed = $_POST['_method'] ?? $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? null;
            if ($spoofed) {
                $spoofed = strtolower($spoofed);
                if (in_array($spoofed, ['put', 'patch', 'delete'], true)) {
                    return $spoofed;
                }
            }
        }

        return $method;
    }

    /**
     * Alias for method() to match PSR-7 / Symfony conventions
     */
    public function getMethod(): string
    {
        return $this->method();
    }

    public function isGet(): bool
    {
        return $this->method() === 'get';
    }

    public function isPost(): bool
    {
        return $this->method() === 'post';
    }

    public function isPut(): bool
    {
        return $this->method() === 'put';
    }

    public function isPatch(): bool
    {
        return $this->method() === 'patch';
    }

    public function isDelete(): bool
    {
        return $this->method() === 'delete';
    }

    /**
     * Determine if the request was made via AJAX or expects JSON response
     */
    public function isAjax(): bool
    {
        return $this->isApi()
            || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json');
    }

    /**
     * Determine if this is an API request (/api or /api/*).
     */
    public function isApi(): bool
    {
        $path = $this->getPath();
        return $path === '/api' || str_starts_with($path, '/api/');
    }

    /**
     * Retrieve and sanitize request input parameters (cached per Request instance)
     */
    public function getBody(): array
    {
        if ($this->cachedBody !== null) {
            return $this->cachedBody;
        }

        $body = [];
        $actualMethod = strtolower($_SERVER['REQUEST_METHOD'] ?? 'get');

        if ($actualMethod === 'get') {
            foreach ($_GET as $key => $value) {
                $body[$key] = $this->sanitize($value);
            }
        }

        if ($actualMethod === 'post') {
            // POST carries body for POST, PUT, PATCH, DELETE (via method spoofing)
            $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
            if (str_contains($contentType, 'application/json')) {
                foreach ($this->decodeJsonBody() as $key => $value) {
                    $body[$key] = $this->sanitize($value);
                }
            } else {
                foreach ($_POST as $key => $value) {
                    if ($key === '_method') continue; // Don't include spoofing field
                    $body[$key] = $this->sanitize($value);
                }
            }
        }

        // Native PUT/PATCH/DELETE (non-spoofed, e.g. from API clients)
        if (in_array($actualMethod, ['put', 'patch', 'delete'], true)) {
            $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
            if (str_contains($contentType, 'application/json')) {
                foreach ($this->decodeJsonBody() as $key => $value) {
                    $body[$key] = $this->sanitize($value);
                }
            } else {
                // Parse form-encoded body from php://input for PUT/PATCH/DELETE
                parse_str($this->getRawRequestContent(), $parsed);
                foreach ($parsed as $key => $value) {
                    if ($key === '_method') continue;
                    $body[$key] = $this->sanitize($value);
                }
            }
        }

        return $this->cachedBody = $body;
    }

    /**
     * Retrieve raw, unsanitized request input parameters (cached per Request instance)
     */
    public function getRawBody(): array
    {
        if ($this->cachedRawBody !== null) {
            return $this->cachedRawBody;
        }

        $body = [];
        $actualMethod = strtolower($_SERVER['REQUEST_METHOD'] ?? 'get');

        if ($actualMethod === 'get') {
            foreach ($_GET as $key => $value) {
                $body[$key] = $value;
            }
        }

        if ($actualMethod === 'post') {
            $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
            if (str_contains($contentType, 'application/json')) {
                foreach ($this->decodeJsonBody() as $key => $value) {
                    $body[$key] = $value;
                }
            } else {
                foreach ($_POST as $key => $value) {
                    if ($key === '_method') continue;
                    $body[$key] = $value;
                }
            }
        }

        if (in_array($actualMethod, ['put', 'patch', 'delete'], true)) {
            $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
            if (str_contains($contentType, 'application/json')) {
                foreach ($this->decodeJsonBody() as $key => $value) {
                    $body[$key] = $value;
                }
            } else {
                parse_str($this->getRawRequestContent(), $parsed);
                foreach ($parsed as $key => $value) {
                    if ($key === '_method') continue;
                    $body[$key] = $value;
                }
            }
        }

        return $this->cachedRawBody = $body;
    }

    /**
     * Decode the JSON request body, throwing a 400 exception on malformed JSON.
     */
    protected function decodeJsonBody(): array
    {
        $raw = trim($this->getRawRequestContent());
        if ($raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \Exception('Malformed JSON request body.', 400, $e);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Get sanitized query string parameters ($_GET), independent of the HTTP method.
     */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($this->cachedQuery === null) {
            $query = [];
            foreach ($_GET as $k => $v) {
                $query[$k] = $this->sanitize($v);
            }
            $this->cachedQuery = $query;
        }

        if ($key === null) {
            return $this->cachedQuery;
        }

        return array_key_exists($key, $this->cachedQuery) ? $this->cachedQuery[$key] : $default;
    }

    /**
     * Clear cached parsed input (used in tests when globals are mutated).
     */
    public function resetInputCache(): void
    {
        $this->cachedBody = null;
        $this->cachedRawBody = null;
        $this->cachedQuery = null;
    }

    /**
     * Get a specific raw, unsanitized input parameter by key
     * Useful for rich text / WYSIWYG editor content that legitimately contains HTML
     */
    public function getRaw(string $key, mixed $default = null): mixed
    {
        $raw = $this->getRawBody();
        return $raw[$key] ?? $default;
    }

    /**
     * Get a specific input parameter by key (sanitized)
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $body = $this->getBody();
        return $body[$key] ?? $default;
    }

    /**
     * Check if a parameter exists in the request body
     */
    public function has(string $key): bool
    {
        $body = $this->getBody();
        return isset($body[$key]) && $body[$key] !== '';
    }

    /**
     * Get a parameter as a trimmed string
     */
    public function getString(string $key, string $default = ''): string
    {
        $val = $this->get($key, $default);
        if (is_array($val)) {
            return $default;
        }
        return trim((string)$val);
    }

    /**
     * Get a parameter as an integer
     */
    public function getInt(string $key, int $default = 0): int
    {
        $val = $this->get($key, $default);
        if (!is_numeric($val)) {
            return $default;
        }
        return (int)$val;
    }

    /**
     * Get a parameter as a boolean
     */
    public function getBool(string $key, bool $default = false): bool
    {
        $val = $this->get($key, $default);
        return filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * Get a parameter as an array
     */
    public function getArray(string $key, array $default = []): array
    {
        $val = $this->get($key, $default);
        return is_array($val) ? $val : $default;
    }

    /**
     * Check if the current request path matches a pattern (supports wildcards e.g. 'admin/*')
     */
    // public function is(string $pattern): bool
    // {
    //     $path = trim($this->getPath(), '/');
    //     $pattern = trim($pattern, '/');

    //     // Convert '*' to regex wildcard match
    //     $regex = str_replace('*', '.*', $pattern);
    //     $regex = "@^" . $regex . "$@i";

    //     return (bool)preg_match($regex, $path);
    // }

    public function is(string|array ...$patterns): bool
    {
        $path = trim($this->getPath(), '/');

        $patterns = array_merge(
            ...array_map(
                fn($pattern) => is_array($pattern) ? $pattern : [$pattern],
                $patterns
            )
        );

        foreach ($patterns as $pattern) {
            if (!is_string($pattern)) {
                continue;
            }
            
            $pattern = trim($pattern, '/');

            $regex = preg_quote($pattern, '@');
            $regex = str_replace('\*', '.*', $regex);

            if (preg_match("@^{$regex}$@i", $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the full absolute request URL
     */
    public function getFullUrl(): string
    {
        $scheme = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        return $scheme . '://' . $host . $uri;
    }

    /**
     * Get all input parameters (alias for getBody())
     */
    public function all(): array
    {
        return $this->getBody();
    }

    /**
     * Retrieve a subset of request input parameters.
     *
     *   $data = $request->only(['name', 'email']);
     *   $data = $request->only('name', 'email');
     */
    public function only(string|array ...$keys): array
    {
        $keys = array_merge(
            ...array_map(fn($k) => is_array($k) ? $k : [$k], $keys)
        );

        $body = $this->getBody();
        $results = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $body)) {
                $results[$key] = $body[$key];
            }
        }

        return $results;
    }

    /**
     * Retrieve all input parameters except specified keys.
     *
     *   $data = $request->except(['_token', '_method']);
     *   $data = $request->except('_token', '_method');
     */
    public function except(string|array ...$keys): array
    {
        $keys = array_merge(
            ...array_map(fn($k) => is_array($k) ? $k : [$k], $keys)
        );

        $body = $this->getBody();
        foreach ($keys as $key) {
            unset($body[$key]);
        }

        return $body;
    }

    /**
     * Get a request header value.
     */
    public function header(string $key, ?string $default = null): ?string
    {
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $key));
        
        if (isset($_SERVER[$serverKey])) {
            return $_SERVER[$serverKey];
        }

        if (in_array(strtolower($key), ['content-type', 'content_type'], true) && isset($_SERVER['CONTENT_TYPE'])) {
            return $_SERVER['CONTENT_TYPE'];
        }
        if (in_array(strtolower($key), ['content-length', 'content_length'], true) && isset($_SERVER['CONTENT_LENGTH'])) {
            return $_SERVER['CONTENT_LENGTH'];
        }

        return $default;
    }

    /**
     * Retrieve a Bearer token from the Authorization header.
     */
    public function bearerToken(): ?string
    {
        $header = $this->header('Authorization') ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/Bearer\s+(.+)$/i', $header, $matches)) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * Get client IP address
     */
    public function ip(): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? null;
        $trusted = $this->trustedProxyAddresses();

        if ($remote !== null && !$this->ipMatchesAny($remote, $trusted)) {
            return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '127.0.0.1';
        }

        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $header) {
            $value = $_SERVER[$header] ?? null;
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            foreach (array_map('trim', explode(',', $value)) as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
        }

        return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '127.0.0.1';
    }

    public function getRawRequestContent(): string
    {
        if ($this->rawRequestContent === null) {
            $this->rawRequestContent = (string)@file_get_contents('php://input');
        }
        return $this->rawRequestContent;
    }

    protected function trustedProxyAddresses(): array
    {
        $configured = [];
        if (isset(Application::$app)) {
            $configured = Application::$app->config['trusted_proxies'] ?? [];
        }
        if (empty($configured)) {
            $configured = array_values(array_filter(array_map('trim', explode(',', $_ENV['TRUSTED_PROXIES'] ?? '127.0.0.1,::1'))));
        }
        return $configured;
    }

    protected function ipMatchesAny(string $ip, array $trusted): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        foreach ($trusted as $entry) {
            if (str_contains($entry, '/')) {
                if ($this->ipMatchesCidr($ip, $entry)) {
                    return true;
                }
            } elseif (hash_equals($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    protected function ipMatchesCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr, 2);
        $bits = (int)$bits;
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;
        if (substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xff << (8 - $remainingBits)) & 0xff;
        return ((ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask));
    }

    /**
     * Recursively sanitize values to prevent XSS
     */
    private function sanitize(mixed $value): mixed
    {
        if (isset(Application::$app)) {
            $config = Application::$app->config['security']['input_sanitization'] ?? [];
            if (($config['enabled'] ?? true) === false) {
                return $value;
            }
        }

        return XssSanitizer::clean($value);
    }
}

