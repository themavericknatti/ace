<?php

namespace Ace;

class Response
{
    protected int $statusCode = 200;
    /** @var array<string, string> */
    protected array $headers = [];
    /**
     * Set HTTP response status code
     */
    public function setStatusCode(int $code): void
    {
        $this->statusCode = $code;
        if (!headers_sent()) {
            http_response_code($code);
        }
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getHeader(string $name): ?string
    {
        foreach ($this->headers as $headerName => $value) {
            if (strcasecmp($headerName, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Fluent alias for setStatusCode
     */
    public function status(int $code): self
    {
        $this->setStatusCode($code);
        return $this;
    }

    /**
     * Set HTTP response header
     */
    public function setHeader(string $name, string $value): void
    {
        foreach (array_keys($this->headers) as $existingName) {
            if (strcasecmp($existingName, $name) === 0) {
                unset($this->headers[$existingName]);
            }
        }
        $this->headers[$name] = $value;

        if (!headers_sent()) {
            header("$name: $value");
        }
    }

    /**
     * Fluent alias for setHeader
     */
    public function header(string $name, string $value): self
    {
        $this->setHeader($name, $value);
        return $this;
    }

    /**
     * Redirect to another URL, auto-detecting base subdirectories for local environment
     */
    public function redirect(string $url, int $statusCode = 302, array $flashData = []): void
    {
        $this->setStatusCode($statusCode);

        if (!empty($flashData)) {
            $session = Application::$app->session;
            if ($session) {
                foreach ($flashData as $key => $value) {
                    $session->setFlash($key, $value);
                }
            }
        }

        // Strip CR/LF to prevent response header injection.
        $url = str_replace(["\r", "\n"], '', $url);

        // If it's an absolute URL, redirect directly
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            if (!headers_sent()) {
                header('Location: ' . $url);
            }
            if (php_sapi_name() !== 'cli') {
                exit;
            }
            return;
        }

        // Prepend base folder for local subdirectory installations (e.g. /mvc/public)
        if (str_starts_with($url, '/')) {
            $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
            $baseDir = dirname($scriptName);
            $baseDir = str_replace('\\', '/', $baseDir);
            
            if ($baseDir !== '/' && !empty($baseDir)) {
                if (str_ends_with($baseDir, '/public') && !str_contains($_SERVER['REQUEST_URI'] ?? '', '/public')) {
                    $baseDir = substr($baseDir, 0, -7);
                }
                $url = rtrim($baseDir, '/') . $url;
            }
        }

        if (!headers_sent()) {
            header('Location: ' . $url);
        }
        if (php_sapi_name() !== 'cli') {
            exit;
        }
    }

    /**
     * Return JSON response
     */
    public function json(mixed $data, int $statusCode = 200, int $options = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES): void
    {
        $this->setStatusCode($statusCode);
        $this->setHeader('Content-Type', 'application/json; charset=utf-8');

        $encoded = json_encode($data, $options);
        if ($encoded === false) {
            $encoded = json_encode([
                'success' => false,
                'status' => 'error',
                'message' => 'Unable to encode JSON response.',
                'code' => 500,
            ]);
            $this->setStatusCode(500);
        }

        echo $encoded;
        if (php_sapi_name() !== 'cli') {
            exit;
        }
    }

    /**
     * Create a JSON response that can be returned from a route or controller.
     */
    public function jsonResponse(
        mixed $data,
        int $statusCode = 200,
        array $headers = [],
        int $options = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ): JsonResponse {
        return new JsonResponse($data, $statusCode, $options, $headers);
    }

    /**
     * Redirect back to the previous page using HTTP_REFERER.
     */
    public function back(int $statusCode = 302, array $flashData = [], string $fallback = '/'): void
    {
        $referer = $_SERVER['HTTP_REFERER'] ?? null;
        $target = $this->isSafeRedirectTarget($referer) ? $referer : $fallback;
        $this->redirect($target, $statusCode, $flashData);
    }

    protected function isSafeRedirectTarget(?string $target): bool
    {
        if (!$target) {
            return false;
        }
        if (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return true;
        }

        $appUrl = $_ENV['APP_URL'] ?? Application::$app->config['url'] ?? null;
        if (!$appUrl) {
            return false;
        }
        $base = parse_url($appUrl);
        $candidate = parse_url($target);
        if (!is_array($base) || !is_array($candidate)) {
            return false;
        }
        return isset($candidate['host'], $base['host'])
            && hash_equals(strtolower($base['host']), strtolower($candidate['host']))
            && (($base['port'] ?? null) === ($candidate['port'] ?? null))
            && (($base['scheme'] ?? null) === ($candidate['scheme'] ?? null));
    }

    /**
     * Return a 204 No Content response.
     */
    public function noContent(): void
    {
        $this->setStatusCode(204);
        if (php_sapi_name() !== 'cli') {
            exit;
        }
    }

    /**
     * Return a file download response.
     */
    public function download(string $filePath, ?string $filename = null, array $headers = []): void
    {
        if (!file_exists($filePath)) {
            throw new \Exception("File not found for download: {$filePath}", 404);
        }

        $filename = $this->sanitizeDownloadFilename($filename ?? $filePath);
        $mime = mime_content_type($filePath) ?: 'application/octet-stream';
        $size = filesize($filePath);

        $defaultHeaders = [
            'Content-Description' => 'File Transfer',
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length' => (string)$size,
            'Expires' => '0',
            'Cache-Control' => 'must-revalidate',
            'Pragma' => 'public',
        ];

        foreach (array_merge($defaultHeaders, $headers) as $name => $value) {
            $this->setHeader($name, $value);
        }

        // Flush any output buffers before streaming file
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        readfile($filePath);
        if (php_sapi_name() !== 'cli') {
            exit;
        }
    }

    /**
     * Return an inline file display response (e.g. for viewing PDFs/images in browser).
     */
    public function file(string $filePath, array $headers = []): void
    {
        if (!file_exists($filePath)) {
            throw new \Exception("File not found: {$filePath}", 404);
        }

        $mime = mime_content_type($filePath) ?: 'application/octet-stream';
        $size = filesize($filePath);

        $defaultHeaders = [
            'Content-Type' => $mime,
            'Content-Length' => (string)$size,
            'Content-Disposition' => 'inline; filename="' . $this->sanitizeDownloadFilename($filePath) . '"',
        ];

        foreach (array_merge($defaultHeaders, $headers) as $name => $value) {
            $this->setHeader($name, $value);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        readfile($filePath);
        if (php_sapi_name() !== 'cli') {
            exit;
        }
    }

    /**
     * Sanitize a filename for Content-Disposition to prevent header injection.
     */
    protected function sanitizeDownloadFilename(string $filename): string
    {
        $filename = str_replace('\\', '/', $filename);
        $filename = basename($filename);
        $filename = preg_replace('/[\x00-\x1F\x7F"\/\\\\]+/', '', $filename) ?? '';
        return $filename !== '' ? $filename : 'download';
    }
}

