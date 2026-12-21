<?php

namespace Ace\Middlewares;

use Ace\Application;
use Ace\Middleware;

class RateLimitMiddleware extends Middleware
{
    public function __construct(
        private int $limit = 60,
        private int $window = 60,
        private ?string $prefix = null
    ) {
    }

    public static function per(int $limit, int $window = 60, ?string $prefix = null): self
    {
        return new self($limit, $window, $prefix);
    }

    protected function run(): void
    {
        $request = Application::$app->request;
        $ip = $request->ip();
        $key = ($this->prefix ? $this->prefix . ':' : '') . $ip;
        $cacheDir = Application::$ROOT_DIR . '/storage/cache';

        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        // Probabilistically prune stale rate-limit files to prevent disk bloat.
        if (random_int(1, 100) === 1) {
            $this->pruneStaleFiles($cacheDir);
        }

        $now = time();
        $cacheFile = $cacheDir . '/rate_limit_' . hash('sha256', $key) . '.json';
        $handle = fopen($cacheFile, 'c+');
        if (!$handle) {
            throw new \RuntimeException('Unable to open rate limit storage.');
        }

        flock($handle, LOCK_EX);
        rewind($handle);
        $data = json_decode(stream_get_contents($handle), true);
        $data = is_array($data) ? $data : [];

        if (!isset($data['time']) || $now - (int)$data['time'] >= $this->window) {
            $data = ['count' => 0, 'time' => $now];
        }

        $data['count']++;
        $remaining = max(0, $this->limit - $data['count']);
        $retryAfter = max(1, $this->window - ($now - (int)$data['time']));

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($data));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        header('X-RateLimit-Limit: ' . $this->limit);
        header('X-RateLimit-Remaining: ' . $remaining);
        header('X-RateLimit-Reset: ' . ((int)$data['time'] + $this->window));

        if ($data['count'] > $this->limit) {
            header('Retry-After: ' . $retryAfter);
            throw new \Exception("Too Many Requests", 429);
        }
    }

    protected function pruneStaleFiles(string $cacheDir): void
    {
        $cutoff = time() - 86400;
        foreach (glob($cacheDir . '/rate_limit_*.json') ?: [] as $file) {
            if (is_file($file) && @filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}
